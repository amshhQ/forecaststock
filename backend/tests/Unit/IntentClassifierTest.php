<?php

namespace Tests\Unit;

use App\Services\Assistant\IntentClassifier;
use Tests\TestCase;

class IntentClassifierTest extends TestCase
{
    private IntentClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new IntentClassifier;
    }

    public function test_normalisasi_sama_dengan_python(): void
    {
        $this->assertSame(['stok', 'tinggal'], $this->classifier->normalize('Brp STOKNYA yg tinggal?!'));
        $this->assertSame(['hanya', 'punya', 'tanya'], $this->classifier->normalize('hanya punya tanya'));
        $this->assertSame(['prediksi', 'minggu', 'depan'], $this->classifier->normalize('perkiraan mgg depan dong'));
    }

    public function test_kata_yang_tidak_dikenal_dianggap_di_luar_topik(): void
    {
        $this->assertSame(['label' => 'di_luar', 'similarity' => 0.0], $this->classifier->classify('zzz qqq'));
        $this->assertSame(['label' => 'di_luar', 'similarity' => 0.0], $this->classifier->classify(''));
    }

    public function test_hasil_klasifikasi_sama_dengan_python_untuk_semua_contoh(): void
    {
        $file = fopen(dirname(__DIR__, 3).'/scripts/asisten/expected_intents.csv', 'r');
        fgetcsv($file, escape: '');
        $count = 0;
        while (($row = fgetcsv($file, escape: '')) !== false) {
            [$text, $label, $similarity] = $row;
            $result = $this->classifier->classify($text);
            $this->assertSame($label, $result['label'], "Kalimat: $text");
            $this->assertSame($similarity, number_format($result['similarity'], 6, '.', ''), "Kalimat: $text");
            $count++;
        }
        fclose($file);
        $this->assertGreaterThan(300, $count);
    }
}
