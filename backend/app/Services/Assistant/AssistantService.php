<?php

namespace App\Services\Assistant;

use App\Models\Product;
use App\Models\User;
use App\Services\StockForecastService;
use App\Services\TrendMomentService;
use App\Support\Format;
use Illuminate\Support\Collection;

/**
 * Asisten hanya membaca data. Semua angka diambil dari StockForecastService,
 * sumber yang sama dengan halaman Prediksi, Rekomendasi Stok, dan Dashboard.
 */
class AssistantService
{
    private const NEEDS_PRODUCT = ['akurasi', 'alasan'];

    private const CAN_USE_PRODUCT = ['prediksi', 'perlu_beli', 'stok', 'akurasi', 'alasan'];

    public const SUGGESTIONS = [
        'Barang apa yang perlu dibeli?',
        'Stok apa yang hampir habis?',
        'Prediksi minggu ini',
        'Ada data yang perlu dicek?',
    ];

    public function __construct(
        private IntentClassifier $classifier,
        private StockForecastService $forecasts,
        private DataCheckService $checks,
    ) {}

    public function answer(User $user, string $message, ?int $productId = null): array
    {
        $products = $user->products()->with('sales')->orderBy('name')->get();
        $words = preg_split('/[^a-z0-9]+/', strtolower($message), -1, PREG_SPLIT_NO_EMPTY);

        if ($productId !== null) {
            $match = ['product' => $products->firstWhere('id', $productId), 'choices' => [], 'used' => []];
        } else {
            $match = $this->matchProduct($words, $products);
        }
        $rest = implode(' ', array_diff_key($words, array_flip($match['used'])));
        $result = $this->classifier->classify($rest);
        $intent = $result['label'];

        // Hanya menyebut nama barang, misalnya "gula pasir": dijawab dengan prediksinya.
        if ($intent === IntentClassifier::UNKNOWN && ($match['product'] || $match['choices']) && $this->classifier->normalize($rest) === []) {
            $intent = 'prediksi';
        }

        $reply = $this->reply($user, $intent, $match, $products, $rest);

        $user->chatLogs()->create([
            'question' => $message,
            'intent' => $intent,
            'similarity' => $result['similarity'],
            'product_id' => $reply['product']['id'] ?? null,
        ]);

        return [
            'intent' => $intent,
            'similarity' => $result['similarity'],
            'understood' => $intent !== IntentClassifier::UNKNOWN,
            'product' => null,
            'choices' => [],
            'link' => null,
            'suggestions' => [],
            ...$reply,
        ];
    }

    /**
     * Cari produk yang disebut di pertanyaan. Cocok persis didahulukan, lalu salah ketik ringan.
     * Kalau ada beberapa produk yang sama cocoknya, asisten bertanya balik.
     */
    private function matchProduct(array $words, Collection $products): array
    {
        $none = ['product' => null, 'choices' => [], 'used' => []];
        if ($products->isEmpty()) {
            return $none;
        }
        $units = $this->classifier->model()['satuan'];
        $stopwords = $this->classifier->model()['stopword'];

        foreach ([false, true] as $fuzzy) {
            $full = [];
            $partial = [];
            foreach ($products as $product) {
                $nameTokens = preg_split('/[^a-z0-9]+/', strtolower($product->name), -1, PREG_SPLIT_NO_EMPTY);
                $used = [];
                $meaningful = 0;
                foreach ($nameTokens as $nameToken) {
                    $pos = $this->findWord($nameToken, $words, $fuzzy);
                    if ($pos === null) {
                        continue;
                    }
                    $used[] = $pos;
                    $word = $words[$pos];
                    if (ctype_alpha($nameToken) && strlen($nameToken) >= 3 && ! in_array($nameToken, $units, true)
                        && ! in_array($word, $stopwords, true) && ! $this->classifier->knows($word)) {
                        $meaningful++;
                    }
                }
                if ($used && count($used) === count($nameTokens)) {
                    $full[] = [$product, count($nameTokens), $used];
                } elseif ($meaningful > 0) {
                    $partial[] = [$product, $meaningful, $used];
                }
            }

            $candidates = $full ?: $partial;
            if (! $candidates) {
                continue;
            }
            $best = max(array_column($candidates, 1));
            $top = array_values(array_filter($candidates, fn ($c) => $c[1] === $best));
            if (count($top) === 1) {
                return ['product' => $top[0][0], 'choices' => [], 'used' => array_unique($top[0][2])];
            }

            return [
                'product' => null,
                'choices' => array_map(fn ($c) => $c[0], $top),
                'used' => array_unique(array_merge(...array_column($top, 2))),
            ];
        }

        return $none;
    }

    private function findWord(string $nameToken, array $words, bool $fuzzy): ?int
    {
        foreach ($words as $pos => $word) {
            if ($word === $nameToken) {
                return $pos;
            }
        }
        // Salah ketik hanya untuk kata huruf, dan bukan kata yang sudah dikenal asisten seperti "stok".
        if (! $fuzzy || ! ctype_alpha($nameToken) || strlen($nameToken) < 4) {
            return null;
        }
        $allowed = strlen($nameToken) >= 7 ? 2 : 1;
        foreach ($words as $pos => $word) {
            if (ctype_alpha($word) && ! $this->classifier->knows($word) && levenshtein($word, $nameToken) <= $allowed) {
                return $pos;
            }
        }

        return null;
    }

    private function reply(User $user, string $intent, array $match, Collection $products, string $rest): array
    {
        if ($intent === IntentClassifier::UNKNOWN) {
            return [
                'lines' => [
                    'Maaf, saya belum paham pertanyaannya, atau pertanyaannya di luar yang bisa saya bantu.',
                    'Saya bisa menjawab soal prediksi penjualan, stok, barang yang perlu dibeli, akurasi prediksi, alasan prediksi naik atau turun, cara memakai aplikasi, dan pengecekan data.',
                ],
                'suggestions' => self::SUGGESTIONS,
            ];
        }
        if ($intent === 'cara_pakai') {
            return $this->howTo($this->classifier->normalize($rest));
        }
        if ($intent === 'cek_data') {
            return $this->dataCheck($user);
        }

        if ($match['choices']) {
            return $this->askProduct('Ada beberapa produk yang cocok. Produk mana yang dimaksud?', $match['choices']);
        }
        $product = $match['product'];
        if ($product === null && in_array($intent, self::NEEDS_PRODUCT, true)) {
            $label = $intent === 'akurasi' ? 'akurasinya' : 'alasan prediksinya';

            return $this->askProduct("Produk mana yang ingin dilihat {$label}?", $products->all());
        }

        $notFound = null;
        if ($product === null && in_array($intent, self::CAN_USE_PRODUCT, true)) {
            $unknown = array_values(array_filter($this->classifier->normalize($rest), fn ($w) => ! $this->classifier->knows($w)));
            if ($unknown) {
                $notFound = 'Saya tidak menemukan produk yang cocok dengan "'.implode(' ', $unknown).'" di toko Anda.';
            }
        }

        $result = $product
            ? $this->productReply($intent, $product)
            : $this->storeReply($intent, $products);
        if ($notFound) {
            array_unshift($result['lines'], $notFound);
        }

        return $result;
    }

    private function askProduct(string $question, array $products): array
    {
        return [
            'lines' => [$question],
            'choices' => array_map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name], array_slice($products, 0, 10)),
        ];
    }

    private function productReply(string $intent, Product $product): array
    {
        $row = $this->forecasts->forProduct($product);
        $name = $product->name;
        $unit = $product->unit;
        $base = [
            'product' => ['id' => $product->id, 'name' => $name],
            'link' => ['to' => "/prediksi/{$product->id}", 'label' => 'Lihat detail prediksi'],
        ];

        if ($intent === 'stok') {
            $lines = ['Stok '.$name.' sekarang '.Format::number($product->current_stock)." {$unit}, stok minimum ".Format::number($product->min_stock)." {$unit}."];
            if ($product->current_stock <= $product->min_stock) {
                $lines[] = 'Stoknya sudah di batas minimum atau di bawahnya.';
            }

            return [...$base, 'lines' => $lines, 'link' => ['to' => '/produk', 'label' => 'Buka Produk & Stok']];
        }

        if ($row['forecast'] === null) {
            return [...$base, 'link' => null, 'lines' => [
                "Riwayat penjualan {$name} baru {$row['weeks_of_data']} minggu, belum cukup untuk prediksi. Prediksi muncul setelah ada penjualan minimal 2 minggu.",
            ]];
        }

        $forecast = $row['forecast'];
        $value = Format::number($forecast['value']);
        $week = Format::weekLabel($forecast['week_start']);
        $noSeason = $row['weeks_of_data'] < TrendMomentService::MIN_WEEKS_FOR_SEASON;

        return [...$base, 'lines' => match ($intent) {
            'prediksi' => array_values(array_filter([
                "{$name} diperkirakan terjual sekitar {$value} {$unit} pada {$week}.",
                $this->buyLine($row, $unit),
                $row['accuracy']['mape'] ?? null ? 'Akurasi (MAPE) '.Format::number($row['accuracy']['mape']).'%, '.Format::mapeLabel($row['accuracy']['mape']).'.' : null,
                $noSeason ? "Pola musim belum dipakai karena data baru {$row['weeks_of_data']} minggu." : null,
            ])),
            'perlu_beli' => [
                "{$name}: target stok ".Format::number($row['target_stock'])." {$unit}, yaitu prediksi {$value} dibulatkan ke atas lalu ditambah stok minimum ".Format::number($product->min_stock).'.',
                $this->buyLine($row, $unit),
            ],
            'akurasi' => $row['accuracy']['mape'] === null
                ? ["Akurasi {$name} belum bisa diukur karena riwayatnya belum cukup untuk uji mundur."]
                : ["Pada uji mundur {$row['accuracy']['weeks']} minggu terakhir, prediksi {$name} rata-rata meleset ".Format::number($row['accuracy']['mape']).'%, termasuk '.Format::mapeLabel($row['accuracy']['mape']).'.'],
            'alasan' => $this->reasonLines($row, $product),
        }];
    }

    private function buyLine(array $row, string $unit): string
    {
        $stock = Format::number($row['product']['current_stock']);

        return $row['recommended_quantity'] > 0
            ? "Stok sekarang {$stock} {$unit}, jadi perlu beli ".Format::number($row['recommended_quantity'])." {$unit}."
            : "Stok sekarang {$stock} {$unit} sudah cukup, tidak perlu beli.";
    }

    private function reasonLines(array $row, Product $product): array
    {
        $forecast = $row['forecast'];
        $unit = $product->unit;
        $b = $forecast['b'];
        $lines = [match (true) {
            $b > 0 => "Tren penjualan {$product->name} naik sekitar ".Format::decimal($b)." {$unit} per minggu.",
            $b < 0 => "Tren penjualan {$product->name} turun sekitar ".Format::decimal(abs($b))." {$unit} per minggu.",
            default => "Tren penjualan {$product->name} datar.",
        }];

        if ($row['weeks_of_data'] >= TrendMomentService::MIN_WEEKS_FOR_SEASON) {
            $si = $forecast['seasonal_index'];
            if ($si > 1) {
                $lines[] = 'Bulan itu biasanya lebih ramai dari rata-rata (indeks musim '.Format::decimal($si).').';
            } elseif ($si < 1) {
                $lines[] = 'Bulan itu biasanya lebih sepi dari rata-rata (indeks musim '.Format::decimal($si).').';
            }
            $lines[] = 'Nilai tren '.Format::number($forecast['trend']).' dikali indeks musim '.Format::decimal($si).' menghasilkan prediksi '.Format::number($forecast['value'])." {$unit}.";
        } else {
            $lines[] = "Pola musim belum dipakai karena data baru {$row['weeks_of_data']} minggu, jadi prediksi ".Format::number($forecast['value'])." {$unit} diambil dari garis tren saja.";
        }

        $weeks = $this->forecasts->weeklySales($product);
        [$lastWeek, $lastQuantity] = end($weeks);
        $lines[] = 'Minggu terakhir yang lengkap ('.Format::week($lastWeek).') terjual '.Format::number($lastQuantity)." {$unit}.";

        return $lines;
    }

    private function storeReply(string $intent, Collection $products): array
    {
        $rows = $this->forecasts->forProducts($products);

        if ($intent === 'stok') {
            $low = $products->filter(fn ($p) => $p->current_stock <= $p->min_stock);

            return [
                'lines' => $low->isEmpty()
                    ? ['Tidak ada stok yang di bawah atau sama dengan batas minimum.']
                    : ['Stok yang sudah di batas minimum atau di bawahnya:', ...$low->map(fn ($p) => "- {$p->name}: ".Format::number($p->current_stock)." {$p->unit} (minimum ".Format::number($p->min_stock).')')->values()],
                'link' => ['to' => '/produk', 'label' => 'Buka Produk & Stok'],
            ];
        }

        if ($intent === 'perlu_beli') {
            $items = array_values(array_filter($rows, fn ($r) => $r['status'] === 'perlu_restock'));
            usort($items, fn ($x, $y) => $y['recommended_quantity'] <=> $x['recommended_quantity']);
            $lines = $items
                ? ['Barang yang perlu dibeli menurut prediksi:', ...array_map(fn ($r) => "- {$r['product']['name']}: beli ".Format::number($r['recommended_quantity'])." {$r['product']['unit']} (stok ".Format::number($r['product']['current_stock']).', target '.Format::number($r['target_stock']).')', $items)]
                : ['Belum ada barang yang perlu dibeli. Stok semua produk masih cukup untuk prediksi berikutnya.'];
            $missing = count(array_filter($rows, fn ($r) => $r['status'] === 'data_kurang'));
            if ($missing) {
                $lines[] = "{$missing} produk belum dihitung karena data penjualannya kurang dari 2 minggu.";
            }

            return ['lines' => $lines, 'link' => ['to' => '/rekomendasi', 'label' => 'Buka Rekomendasi Stok']];
        }

        $withForecast = array_values(array_filter($rows, fn ($r) => $r['forecast'] !== null));
        if (! $withForecast) {
            return ['lines' => ['Belum ada produk yang bisa diprediksi. Prediksi muncul setelah ada penjualan minimal 2 minggu.']];
        }
        usort($withForecast, fn ($x, $y) => $y['forecast']['value'] <=> $x['forecast']['value']);
        $top = array_slice($withForecast, 0, 5);
        $sameWeek = count(array_unique(array_map(fn ($r) => $r['forecast']['week_start'], $top))) === 1;

        return [
            'lines' => [
                $sameWeek ? 'Perkiraan penjualan tertinggi untuk '.Format::weekLabel($top[0]['forecast']['week_start']).':' : 'Perkiraan penjualan tertinggi:',
                ...array_map(fn ($r) => "- {$r['product']['name']}: ".Format::number($r['forecast']['value'])." {$r['product']['unit']}"
                    .($sameWeek ? '' : ' ('.Format::weekLabel($r['forecast']['week_start']).')'), $top),
            ],
            'link' => ['to' => '/prediksi', 'label' => 'Buka halaman Prediksi'],
        ];
    }

    private function dataCheck(User $user): array
    {
        $checks = $this->checks->run($user);
        if (! $checks) {
            return ['lines' => ['Tidak ada yang perlu dicek. Data penjualan dan stok terlihat wajar.']];
        }

        return ['lines' => [
            count($checks).' hal yang perlu diperhatikan:',
            ...array_map(fn ($c) => "- {$c['message']}", $checks),
        ]];
    }

    /** Langkah singkat sesuai menu di aplikasi, diambil dari panduan pengguna. */
    private function howTo(array $tokens): array
    {
        $topics = [
            [['download', 'unduh', 'laporan', 'report'], 'Buka Dashboard, lalu tekan Download Report. File Excel berisi ringkasan toko dan data semua produk akan tersimpan.', '/'],
            [['rusak', 'kedaluwarsa', 'hilang', 'expired', 'pecah'], 'Buka Produk & Stok, tekan tombol Stok pada produknya, pilih Barang rusak, kedaluwarsa, atau hilang, lalu isi jumlah dan tanggalnya. Stok berkurang dan tercatat di riwayat stok.', '/produk'],
            [['opname', 'rak'], 'Hitung barang di rak atau gudang. Buka Produk & Stok, tekan tombol Stok, pilih Stok opname, lalu isi hasil hitungnya. Stok disamakan dengan hasil hitung dan selisihnya tercatat.', '/produk'],
            [['impor', 'import', 'csv', 'excel', 'upload', 'unggah'], 'Buka Penjualan, tekan Impor CSV, lalu pilih file berisi kolom sku, date (YYYY-MM-DD), dan quantity. Centang Kurangi stok kalau isinya penjualan terbaru. Tombol Unduh contoh CSV menyiapkan contoh filenya.', '/penjualan'],
            [['masuk', 'datang', 'pemasok', 'supplier', 'kiriman'], 'Buka Produk & Stok, tekan tombol Stok pada produknya, pilih Barang masuk dari pemasok, lalu isi jumlah dan tanggalnya. Stok bertambah otomatis.', '/produk'],
            [['hapus', 'salah', 'ganti', 'ubah', 'edit'], 'Untuk penjualan yang salah, catat ulang produk dan tanggal yang sama lewat Catat penjualan, jumlahnya akan diganti. Bisa juga dihapus dari daftar di menu Penjualan, dan stoknya dikembalikan. Data produk diubah lewat tombol Ubah di Produk & Stok.', '/penjualan'],
            [['penjualan', 'jual', 'catat', 'input'], 'Buka Penjualan, tekan Catat penjualan, pilih produk, tanggal, dan jumlah terjual, lalu simpan. Stok berkurang otomatis. Penjualan yang lupa bisa dicatat menyusul dengan tanggal yang sesuai.', '/penjualan'],
            [['skenario', 'promo'], 'Buka Skenario, tambahkan penyesuaian dalam persen, misalnya promo +15% atau hujan -10%, untuk semua produk atau satu kategori. Lalu pilih skenarionya di Rekomendasi Stok.', '/skenario'],
            [['kategori'], 'Buka Kategori untuk menambah, mengubah, atau menghapus kategori. Menghapus kategori tidak menghapus produknya.', '/kategori'],
            [['reset', 'demo'], 'Di akun demo, tekan Reset data demo pada banner kuning di bagian atas untuk mengembalikan data ke kondisi awal.', '/'],
            [['toko', 'pengaturan'], 'Buka Pengaturan Toko untuk mengubah nama pemilik, nama toko, dan jenis toko.', '/pengaturan'],
            [['produk', 'daftar', 'tambah', 'awal'], 'Buka Produk & Stok, tekan Tambah produk, lalu isi SKU, nama, satuan, kategori, stok awal, dan stok minimum.', '/produk'],
        ];
        foreach ($topics as [$keywords, $text, $to]) {
            if (array_intersect($keywords, $tokens)) {
                return ['lines' => [$text], 'link' => ['to' => $to, 'label' => 'Buka menunya']];
            }
        }

        return ['lines' => [
            'Urutan memakai ForecastStock:',
            '- Isi Kategori dan Produk & Stok dulu.',
            '- Catat penjualan setiap hari di menu Penjualan.',
            '- Catat barang masuk, barang rusak, dan stok opname lewat tombol Stok di Produk & Stok.',
            '- Sebelum belanja, buka Rekomendasi Stok.',
            'Tanyakan saja, misalnya "cara stok opname" atau "cara impor CSV".',
        ]];
    }
}
