<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\Assistant\DataCheckService;
use App\Services\StockForecastService;
use App\Services\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DataCheckTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    private function product(string $name = 'Gula', int $stock = 100, int $minStock = 5): Product
    {
        return $this->user->products()->create(['sku' => strtoupper(substr(md5($name), 0, 8)), 'name' => $name, 'unit' => 'pcs', 'current_stock' => $stock, 'min_stock' => $minStock]);
    }

    /** Penjualan harian berurutan, dimulai $days hari lalu sampai kemarin. */
    private function dailySales(Product $product, array $quantities): void
    {
        $days = count($quantities);
        foreach ($quantities as $i => $quantity) {
            $product->sales()->create(['sale_date' => Carbon::today()->subDays($days - $i)->toDateString(), 'quantity' => $quantity]);
        }
    }

    private function checks(): array
    {
        return app(DataCheckService::class)->run($this->user);
    }

    private function types(): array
    {
        return array_column($this->checks(), 'type');
    }

    private function normalPattern(int $days): array
    {
        return array_map(fn ($i) => [9, 10, 11, 10, 12, 8, 10][$i % 7], range(0, $days - 1));
    }

    public function test_penjualan_yang_melonjak_jauh_ditandai(): void
    {
        $product = $this->product();
        $this->dailySales($product, [...$this->normalPattern(60), 100]);

        $check = collect($this->checks())->firstWhere('type', 'penjualan_tidak_wajar');

        $this->assertNotNull($check);
        $this->assertSame('perlu_dicek', $check['level']);
        $this->assertSame($product->id, $check['product_id']);
        $this->assertStringContainsString('100 pcs', $check['message']);
    }

    public function test_penjualan_yang_masih_wajar_tidak_ditandai(): void
    {
        $this->dailySales($this->product(), [...$this->normalPattern(60), 13]);

        $this->assertNotContains('penjualan_tidak_wajar', $this->types());
    }

    public function test_batas_z_score_tiga_tidak_ikut_ditandai(): void
    {
        // Penjualan selalu 10, simpangan baku dianggap minimal 1, jadi 13 tepat z = 3 dan 14 di atasnya.
        $product = $this->product();
        $this->dailySales($product, [...array_fill(0, 30, 10), 13]);
        $this->assertNotContains('penjualan_tidak_wajar', $this->types());

        $product->sales()->latest('sale_date')->first()->update(['quantity' => 14]);
        $this->assertContains('penjualan_tidak_wajar', $this->types());
    }

    public function test_riwayat_terlalu_sedikit_tidak_dinilai(): void
    {
        $this->dailySales($this->product(), [10, 10, 10, 10, 10, 10, 10, 100]);

        $this->assertNotContains('penjualan_tidak_wajar', $this->types());
    }

    public function test_lonjakan_lama_tidak_ditandai_lagi(): void
    {
        $this->dailySales($this->product(), [...$this->normalPattern(60), 100, ...$this->normalPattern(10)]);

        $this->assertNotContains('penjualan_tidak_wajar', $this->types());
    }

    public function test_penjualan_hari_ini_belum_dicatat(): void
    {
        $product = $this->product();
        $this->dailySales($product, $this->normalPattern(20));
        $this->assertContains('belum_ada_penjualan_hari_ini', $this->types());

        $product->sales()->create(['sale_date' => Carbon::today()->toDateString(), 'quantity' => 5]);
        $this->assertNotContains('belum_ada_penjualan_hari_ini', $this->types());
    }

    public function test_toko_tanpa_produk_tidak_diberi_peringatan(): void
    {
        $this->assertSame([], $this->checks());
    }

    public function test_selisih_opname_besar_ditandai(): void
    {
        $product = $this->product('Gula', 100);
        app(StockLedger::class)->move($product, 'opname', 80, Carbon::today()->subDays(3)->toDateString());
        app(StockLedger::class)->move($product->fresh(), 'masuk', 20, Carbon::today()->subDays(2)->toDateString());

        $check = collect($this->checks())->firstWhere('type', 'selisih_opname');

        $this->assertNotNull($check);
        $this->assertStringContainsString('100 pcs', $check['message']);
        $this->assertStringContainsString('80 pcs', $check['message']);
    }

    public function test_selisih_opname_kecil_atau_lama_tidak_ditandai(): void
    {
        $product = $this->product('Gula', 100);
        app(StockLedger::class)->move($product, 'opname', 95, Carbon::today()->subDays(3)->toDateString());
        $other = $this->product('Beras', 100);
        app(StockLedger::class)->move($other, 'opname', 50, Carbon::today()->subDays(40)->toDateString());

        $this->assertNotContains('selisih_opname', $this->types());
    }

    public function test_data_kurang_untuk_prediksi_dan_musim(): void
    {
        $this->dailySales($this->product('Baru'), array_fill(0, 3, 5));
        $this->dailySales($this->product('Sedang'), array_fill(0, 35, 5));

        $checks = collect($this->checks());

        $this->assertStringContainsString('Baru', $checks->firstWhere('type', 'data_kurang')['message']);
        $this->assertStringContainsString('Sedang', $checks->firstWhere('type', 'musim_belum_dipakai')['message']);
    }

    public function test_mape_tinggi_ditandai_sesuai_hasil_uji_mundur(): void
    {
        $tidakStabil = $this->product('Tidak Stabil');
        $quantities = [];
        foreach (range(1, 20) as $week) {
            array_push($quantities, ...array_fill(0, 7, $week % 2 ? 1 : 30));
        }
        $this->dailySales($tidakStabil, $quantities);
        $this->dailySales($this->product('Stabil'), $this->normalPattern(140));

        $rows = collect(app(StockForecastService::class)->forProducts($this->user->products()->with('sales')->get()));
        $flagged = collect($this->checks())->where('type', 'mape_tinggi')->pluck('product_id')->all();

        foreach ($rows as $row) {
            $high = ($row['accuracy']['mape'] ?? 0) > 50;
            $this->assertSame($high, in_array($row['product']['id'], $flagged), $row['product']['name']);
        }
        $this->assertContains($tidakStabil->id, $flagged);
    }

    public function test_produk_lama_tidak_terjual_ditandai(): void
    {
        $diam = $this->product('Diam', 40);
        $diam->sales()->create(['sale_date' => Carbon::today()->subDays(30)->toDateString(), 'quantity' => 3]);
        $habis = $this->product('Habis', 0);
        $habis->sales()->create(['sale_date' => Carbon::today()->subDays(30)->toDateString(), 'quantity' => 3]);
        $this->dailySales($this->product('Laris'), $this->normalPattern(10));

        $flagged = collect($this->checks())->where('type', 'lama_tidak_terjual')->pluck('product_id')->all();

        $this->assertSame([$diam->id], $flagged);
    }

    public function test_peringatan_perlu_dicek_ditampilkan_lebih_dulu(): void
    {
        $this->dailySales($this->product(), [...$this->normalPattern(60), 100]);

        $levels = array_column($this->checks(), 'level');

        $this->assertSame('perlu_dicek', $levels[0]);
        $this->assertSame($levels, [...array_filter($levels, fn ($l) => $l === 'perlu_dicek'), ...array_filter($levels, fn ($l) => $l === 'info')]);
    }

    public function test_data_toko_lain_tidak_ikut_diperiksa(): void
    {
        $this->dailySales($this->product(), [...$this->normalPattern(60), 100]);

        $other = User::factory()->create();
        $this->assertSame([], app(DataCheckService::class)->run($other));
    }

    public function test_endpoint_pemeriksaan_dan_pertanyaan_cek_data(): void
    {
        $this->dailySales($this->product(), [...$this->normalPattern(60), 100]);

        $this->getJson('/api/assistant/checks')->assertOk()->assertJsonFragment(['type' => 'penjualan_tidak_wajar']);
        $text = implode("\n", $this->postJson('/api/assistant/chat', ['message' => 'ada data yang aneh tidak'])->json('lines'));
        $this->assertStringContainsString('100 pcs', $text);
    }
}
