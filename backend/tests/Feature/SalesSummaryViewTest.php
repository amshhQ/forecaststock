<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesSummaryViewTest extends TestCase
{
    use RefreshDatabase;

    private function product(User $user, string $sku): Product
    {
        return $user->products()->create(['sku' => $sku, 'name' => 'Produk '.$sku, 'unit' => 'pcs', 'current_stock' => 50, 'min_stock' => 5]);
    }

    public function test_view_merangkum_penjualan_per_produk(): void
    {
        $user = User::factory()->create();
        $gula = $this->product($user, 'GULA');
        foreach (['2026-11-30' => 4, '2026-12-02' => 0, '2026-12-05' => 7] as $date => $quantity) {
            $gula->sales()->create(['sale_date' => $date, 'quantity' => $quantity]);
        }

        $row = DB::table('product_sales_summary')->where('product_id', $gula->id)->first();

        $this->assertSame(3, (int) $row->sale_days);
        $this->assertSame(11, (int) $row->total_quantity);
        $this->assertSame('2026-11-30', substr($row->first_sale_date, 0, 10));
        $this->assertSame('2026-12-05', substr($row->last_sale_date, 0, 10));
    }

    public function test_produk_tanpa_penjualan_tidak_muncul(): void
    {
        $user = User::factory()->create();
        $kopi = $this->product($user, 'KOPI');

        $this->assertFalse(DB::table('product_sales_summary')->where('product_id', $kopi->id)->exists());
    }

    public function test_setiap_produk_dihitung_terpisah(): void
    {
        $user = User::factory()->create();
        $teh = $this->product($user, 'TEH');
        $beras = $this->product(User::factory()->create(), 'BERAS');
        $teh->sales()->create(['sale_date' => '2026-12-01', 'quantity' => 3]);
        $beras->sales()->create(['sale_date' => '2026-12-01', 'quantity' => 20]);

        $totals = DB::table('product_sales_summary')->pluck('total_quantity', 'product_id');

        $this->assertSame(3, (int) $totals[$teh->id]);
        $this->assertSame(20, (int) $totals[$beras->id]);
    }
}
