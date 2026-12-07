<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Format;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07');
    }

    private function demoUser(): User
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', DatabaseSeeder::DEMO_EMAIL)->first();
        Sanctum::actingAs($user);

        return $user;
    }

    private function ask(string $message, ?int $productId = null)
    {
        return $this->postJson('/api/assistant/chat', array_filter(['message' => $message, 'product_id' => $productId]));
    }

    private function text($response): string
    {
        return implode("\n", $response->json('lines'));
    }

    private function product(User $user, string $name, int $stock = 50, int $minStock = 5): Product
    {
        return $user->products()->create(['sku' => strtoupper(substr(md5($name), 0, 8)), 'name' => $name, 'unit' => 'pcs', 'current_stock' => $stock, 'min_stock' => $minStock]);
    }

    public function test_butuh_login(): void
    {
        $this->postJson('/api/assistant/chat', ['message' => 'stok'])->assertUnauthorized();
        $this->getJson('/api/assistant/checks')->assertUnauthorized();
    }

    public function test_pesan_kosong_atau_terlalu_panjang_ditolak(): void
    {
        $this->demoUser();
        $this->ask('')->assertStatus(422);
        $this->ask(str_repeat('a', 301))->assertStatus(422);
    }

    public function test_prediksi_setiap_produk_demo_sama_dengan_halaman_detail(): void
    {
        $user = $this->demoUser();

        foreach ($user->products as $product) {
            $detail = $this->getJson("/api/forecasts/{$product->id}")->json();
            $response = $this->ask("berapa prediksi {$product->name} minggu depan")->assertOk();

            $this->assertSame('prediksi', $response->json('intent'));
            $this->assertSame($product->id, $response->json('product.id'));
            if ($detail['forecast'] === null) {
                $this->assertStringContainsString('belum cukup', $this->text($response));

                continue;
            }
            $this->assertStringContainsString(
                'sekitar '.Format::number($detail['forecast']['value']).' '.$product->unit,
                $this->text($response),
            );
            $this->assertStringContainsString(Format::weekLabel($detail['forecast']['week_start']), $this->text($response));
        }
    }

    public function test_nama_produk_salah_ketik_tetap_dikenali(): void
    {
        $this->demoUser();

        $this->assertSame('Telur Ayam 1 kg', $this->ask('stok telor brp')->json('product.name'));
        $this->assertSame('Teh Botol 350 ml', $this->ask('prediksi teh botl')->json('product.name'));
        $this->assertSame('Air Mineral 600 ml', $this->ask('kenapa air minral naik')->json('product.name'));
    }

    public function test_nama_produk_saja_dijawab_dengan_prediksi(): void
    {
        $this->demoUser();

        $response = $this->ask('gula pasir');
        $this->assertSame('prediksi', $response->json('intent'));
        $this->assertSame('Gula Pasir 1 kg', $response->json('product.name'));
    }

    public function test_produk_yang_mirip_ditanyakan_balik_tanpa_angka(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->product($user, 'Kopi Kapal Api');
        $this->product($user, 'Kopi ABC Susu');

        $response = $this->ask('stok kopi')->assertOk();

        $this->assertNull($response->json('product'));
        $this->assertEqualsCanonicalizing(['Kopi Kapal Api', 'Kopi ABC Susu'], array_column($response->json('choices'), 'name'));
        $this->assertDoesNotMatchRegularExpression('/\d/', $this->text($response));
    }

    public function test_pilihan_produk_dikirim_lewat_product_id(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->product($user, 'Kopi Kapal Api', 12, 4);
        $abc = $this->product($user, 'Kopi ABC Susu', 30, 6);

        $response = $this->ask('stok kopi', $abc->id);

        $this->assertSame($abc->id, $response->json('product.id'));
        $this->assertStringContainsString('Stok Kopi ABC Susu sekarang 30 pcs', $this->text($response));
    }

    public function test_pertanyaan_yang_butuh_produk_tanpa_nama_produk_ditanyakan_balik(): void
    {
        $user = $this->demoUser();

        $response = $this->ask('kenapa prediksinya naik');

        $this->assertSame('alasan', $response->json('intent'));
        $this->assertCount($user->products()->count(), $response->json('choices'));
    }

    public function test_produk_dengan_data_kurang_tidak_diberi_angka_prediksi(): void
    {
        $this->demoUser();

        $text = $this->text($this->ask('prediksi teh botol'));

        $this->assertStringContainsString('belum cukup', $text);
        $this->assertStringNotContainsString('diperkirakan', $text);
    }

    public function test_daftar_yang_perlu_dibeli_sama_dengan_rekomendasi_stok(): void
    {
        $this->demoUser();
        $items = array_filter($this->getJson('/api/recommendations')->json('items'), fn ($r) => $r['status'] === 'perlu_restock');

        $text = $this->text($this->ask('barang apa saja yang harus dibeli'));

        $this->assertNotEmpty($items);
        foreach ($items as $item) {
            $this->assertStringContainsString("{$item['product']['name']}: beli ".Format::number($item['recommended_quantity'])." {$item['product']['unit']}", $text);
        }
        $this->assertSame(count($items), substr_count($text, ': beli '));
    }

    public function test_stok_menipis_sama_dengan_dashboard(): void
    {
        $this->demoUser();
        $low = $this->getJson('/api/dashboard')->json('low_stock');

        $text = $this->text($this->ask('stok apa yang hampir habis'));

        $this->assertNotEmpty($low);
        foreach ($low as $product) {
            $this->assertStringContainsString("{$product['name']}: {$product['current_stock']} {$product['unit']}", $text);
        }
    }

    public function test_akurasi_sama_dengan_mape_di_halaman_detail(): void
    {
        $user = $this->demoUser();
        $product = $user->products()->where('sku', 'AIR-600')->first();
        $mape = $this->getJson("/api/forecasts/{$product->id}")->json('accuracy.mape');

        $text = $this->text($this->ask('seberapa akurat prediksi air mineral'));

        $this->assertStringContainsString(Format::number($mape).'%', $text);
        $this->assertStringContainsString(Format::mapeLabel($mape), $text);
    }

    public function test_alasan_menyebut_tren_dan_indeks_musim_dari_hitungan_yang_sama(): void
    {
        $user = $this->demoUser();
        $product = $user->products()->where('sku', 'AIR-600')->first();
        $forecast = $this->getJson("/api/forecasts/{$product->id}")->json('forecast');

        $text = $this->text($this->ask('kenapa prediksi air mineral segitu'));

        $this->assertStringContainsString(Format::decimal(abs($forecast['b'])), $text);
        $this->assertStringContainsString(Format::decimal($forecast['seasonal_index']), $text);
        $this->assertStringContainsString(Format::number($forecast['value']), $text);
    }

    public function test_cara_pakai_menjawab_sesuai_topik(): void
    {
        $this->demoUser();

        $this->assertStringContainsString('Stok opname', $this->text($this->ask('cara stok opname')));
        $this->assertStringContainsString('Impor CSV', $this->text($this->ask('cara impor csv penjualan')));
    }

    public function test_pertanyaan_di_luar_topik_dijawab_sopan_dan_dicatat(): void
    {
        $user = $this->demoUser();

        $response = $this->ask('resep nasi goreng');

        $this->assertSame('di_luar', $response->json('intent'));
        $this->assertFalse($response->json('understood'));
        $this->assertDatabaseHas('chat_logs', ['user_id' => $user->id, 'question' => 'resep nasi goreng', 'intent' => 'di_luar']);
    }

    public function test_tabel_chat_logs_tidak_menyimpan_kolom_turunan(): void
    {
        // understood selalu bisa dihitung dari intent, jadi tidak disimpan supaya tabel tetap 3NF.
        $this->assertFalse(Schema::hasColumn('chat_logs', 'understood'));
    }

    public function test_pertanyaan_dicatat_dengan_maksud_dan_produknya(): void
    {
        $user = $this->demoUser();
        $product = $user->products()->where('sku', 'GLP-1KG')->first();

        $this->ask('stok gula');

        $this->assertDatabaseHas('chat_logs', ['user_id' => $user->id, 'intent' => 'stok', 'product_id' => $product->id]);
    }

    public function test_data_toko_lain_tidak_terbaca(): void
    {
        $this->demoUser();
        $demoProduct = Product::where('sku', 'GLP-1KG')->first();

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->product($other, 'Sabun Mandi');

        $response = $this->ask('stok gula');
        $this->assertNull($response->json('product'));
        $this->assertStringNotContainsString('Gula', $this->text($response));

        $this->ask('stok gula', $demoProduct->id)->assertStatus(422);
    }

    public function test_jawaban_selalu_sama_dengan_hitungan_untuk_data_acak(): void
    {
        mt_srand(2026);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        for ($i = 1; $i <= 12; $i++) {
            $product = $this->product($user, "Barang Uji{$i}", mt_rand(0, 300), mt_rand(0, 30));
            $days = mt_rand(0, 420);
            $sales = [];
            for ($d = $days; $d >= 1; $d--) {
                if (mt_rand(1, 10) > 2) {
                    $sales[] = ['sale_date' => Carbon::today()->subDays($d)->toDateString(), 'quantity' => mt_rand(0, 5) === 0 ? mt_rand(50, 200) : mt_rand(0, 40)];
                }
            }
            $product->sales()->createMany($sales);

            $detail = $this->getJson("/api/forecasts/{$product->id}")->json();
            $text = $this->text($this->ask("prediksi barang uji{$i}"));
            $stock = $this->text($this->ask("perlu beli barang uji{$i} berapa"));

            if ($detail['forecast'] === null) {
                $this->assertStringContainsString('belum cukup', $text);

                continue;
            }
            $this->assertStringContainsString('sekitar '.Format::number($detail['forecast']['value']).' pcs', $text);
            $this->assertStringContainsString('target stok '.Format::number($detail['target_stock']).' pcs', $stock);
            $this->assertStringContainsString(
                $detail['recommended_quantity'] > 0 ? 'perlu beli '.Format::number($detail['recommended_quantity']).' pcs' : 'tidak perlu beli',
                $stock,
            );
        }
    }

    public function test_asisten_tidak_mengubah_data(): void
    {
        $user = $this->demoUser();
        $before = $user->products()->orderBy('id')->pluck('current_stock')->all();
        $movements = StockMovement::count();

        foreach (['stok gula', 'barang apa yang harus dibeli', 'cek data', 'cara stok opname', 'prediksi air mineral'] as $q) {
            $this->ask($q)->assertOk();
        }
        $this->getJson('/api/assistant/checks')->assertOk();

        $this->assertSame($before, $user->products()->orderBy('id')->pluck('current_stock')->all());
        $this->assertSame($movements, StockMovement::count());
    }
}
