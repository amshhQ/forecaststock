<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\StockForecastService;
use App\Services\TrendMomentService;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Pemeriksaan data yang hanya membaca, untuk mengingatkan pemilik toko. */
class DataCheckService
{
    public const Z_SCORE_LIMIT = 3.0;

    public const RECENT_DAYS = 7;

    public const BASELINE_DAYS = 56;

    public const MIN_BASELINE_RECORDS = 8;

    public const OPNAME_DAYS = 30;

    public const OPNAME_LIMIT = 0.10;

    public const MAPE_LIMIT = 50.0;

    public const IDLE_DAYS = 28;

    public function __construct(private StockForecastService $forecasts) {}

    /** @return list<array{type: string, level: string, message: string, product_id: ?int}> */
    public function run(User $user): array
    {
        $products = $user->products()->with('sales')->orderBy('name')->get();
        if ($products->isEmpty()) {
            return [];
        }

        $checks = [
            ...$this->unusualSales($products),
            ...$this->opnameDifferences($user),
            ...$this->highMape($products),
            ...$this->noSalesToday($user),
            ...$this->notEnoughData($products),
            ...$this->idleProducts($products),
        ];
        usort($checks, fn ($a, $b) => ($a['level'] === 'info') <=> ($b['level'] === 'info'));

        return $checks;
    }

    private function check(string $type, string $level, string $message, ?int $productId = null): array
    {
        return ['type' => $type, 'level' => $level, 'message' => $message, 'product_id' => $productId];
    }

    /** Penjualan 7 hari terakhir yang jauh di atas kebiasaan 8 minggu sebelumnya (z-score di atas 3). */
    private function unusualSales($products): array
    {
        $today = CarbonImmutable::today();
        $checks = [];
        foreach ($products as $product) {
            $sales = $product->sales->sortBy('sale_date');
            foreach ($sales as $sale) {
                $date = CarbonImmutable::parse($sale->sale_date);
                if ($date->lessThan($today->subDays(self::RECENT_DAYS - 1)) || $date->greaterThan($today)) {
                    continue;
                }
                $baseline = $sales
                    ->filter(fn ($s) => $s->sale_date < $sale->sale_date && CarbonImmutable::parse($s->sale_date)->greaterThanOrEqualTo($date->subDays(self::BASELINE_DAYS)))
                    ->pluck('quantity');
                if ($baseline->count() < self::MIN_BASELINE_RECORDS) {
                    continue;
                }
                $mean = $baseline->avg();
                // Simpangan baku minimal 1, supaya penjualan yang selalu sama tidak langsung dianggap aneh.
                $std = max(1.0, sqrt($baseline->map(fn ($q) => ($q - $mean) ** 2)->avg()));
                if (($sale->quantity - $mean) / $std > self::Z_SCORE_LIMIT) {
                    $checks[] = $this->check('penjualan_tidak_wajar', 'perlu_dicek', sprintf(
                        'Penjualan %s tanggal %s tercatat %s %s, padahal biasanya sekitar %s %s per hari. Kalau salah ketik, perbaiki di menu Penjualan.',
                        $product->name, Format::date($date->toDateString()), Format::number($sale->quantity), $product->unit,
                        Format::number($mean), $product->unit,
                    ), $product->id);
                }
            }
        }

        return $checks;
    }

    /** Stok opname 30 hari terakhir yang selisihnya lebih dari 10% stok tercatat sebelumnya. */
    private function opnameDifferences(User $user): array
    {
        // Stok sesudah opname = stok sekarang dikurangi semua perubahan sesudahnya.
        $rows = DB::select(<<<'SQL'
            SELECT m.product_id, p.name, p.unit, m.quantity AS selisih, m.moved_on,
                   p.current_stock - COALESCE((
                       SELECT SUM(later.quantity) FROM stock_movements later
                       WHERE later.product_id = m.product_id AND later.id > m.id
                   ), 0) AS sesudah
            FROM stock_movements m
            JOIN products p ON p.id = m.product_id
            WHERE p.user_id = ? AND m.type = 'opname' AND m.quantity <> 0 AND m.moved_on >= ?
            ORDER BY m.moved_on, m.id
            SQL, [$user->id, CarbonImmutable::today()->subDays(self::OPNAME_DAYS)->toDateString()]);

        $checks = [];
        foreach ($rows as $row) {
            $before = $row->sesudah - $row->selisih;
            if (abs($row->selisih) <= self::OPNAME_LIMIT * max($before, 0)) {
                continue;
            }
            $checks[] = $this->check('selisih_opname', 'perlu_dicek', sprintf(
                'Stok opname %s tanggal %s: tercatat %s %s, hasil hitung %s %s (selisih %s). Pastikan tidak ada penjualan atau barang masuk yang lupa dicatat.',
                $row->name, Format::date($row->moved_on), Format::number($before), $row->unit,
                Format::number($row->sesudah), $row->unit, ($row->selisih > 0 ? '+' : '').Format::number($row->selisih),
            ), $row->product_id);
        }

        return $checks;
    }

    private function highMape($products): array
    {
        $checks = [];
        foreach ($this->forecasts->forProducts($products) as $row) {
            $mape = $row['accuracy']['mape'] ?? null;
            if ($mape !== null && $mape > self::MAPE_LIMIT) {
                $checks[] = $this->check('mape_tinggi', 'perlu_dicek', sprintf(
                    'Prediksi %s rata-rata meleset %s%% (kurang akurat). Pakai angkanya dengan hati-hati, atau sesuaikan dengan skenario.',
                    $row['product']['name'], Format::number($mape),
                ), $row['product']['id']);
            }
        }

        return $checks;
    }

    private function noSalesToday(User $user): array
    {
        $recorded = DB::table('sales')
            ->join('products', 'products.id', '=', 'sales.product_id')
            ->where('products.user_id', $user->id)
            ->whereDate('sales.sale_date', CarbonImmutable::today())
            ->exists();

        return $recorded ? [] : [$this->check('belum_ada_penjualan_hari_ini', 'info', 'Penjualan hari ini belum dicatat. Kalau toko sudah buka, jangan lupa mencatatnya di menu Penjualan.')];
    }

    private function notEnoughData($products): array
    {
        $tooFew = [];
        $noSeason = [];
        foreach ($products as $product) {
            $weeks = count($this->forecasts->weeklySales($product));
            if ($weeks < 2) {
                $tooFew[] = $product->name;
            } elseif ($weeks < TrendMomentService::MIN_WEEKS_FOR_SEASON) {
                $noSeason[] = $product->name;
            }
        }

        $checks = [];
        if ($tooFew) {
            $checks[] = $this->check('data_kurang', 'info', 'Belum bisa diprediksi karena penjualannya belum sampai 2 minggu: '.implode(', ', $tooFew).'.');
        }
        if ($noSeason) {
            $checks[] = $this->check('musim_belum_dipakai', 'info', 'Pola musim belum dipakai karena datanya belum 52 minggu, jadi prediksinya hanya dari tren: '.implode(', ', $noSeason).'.');
        }

        return $checks;
    }

    private function idleProducts($products): array
    {
        $limit = CarbonImmutable::today()->subDays(self::IDLE_DAYS);
        $lastSales = DB::table('product_sales_summary')
            ->whereIn('product_id', $products->pluck('id'))
            ->pluck('last_sale_date', 'product_id');
        $checks = [];
        foreach ($products as $product) {
            if ($product->current_stock <= 0) {
                continue;
            }
            $last = $lastSales[$product->id] ?? null;
            $since = $last ? CarbonImmutable::parse($last) : CarbonImmutable::parse($product->created_at)->startOfDay();
            if ($since->lessThan($limit)) {
                $checks[] = $this->check('lama_tidak_terjual', 'info', sprintf(
                    '%s %s, padahal stoknya masih %s %s. Cek apakah barangnya rusak, kedaluwarsa, atau lupa dicatat.',
                    $product->name,
                    $last ? 'tidak terjual sejak '.Format::date($since->toDateString()) : 'belum pernah terjual',
                    Format::number($product->current_stock), $product->unit,
                ), $product->id);
            }
        }

        return $checks;
    }
}
