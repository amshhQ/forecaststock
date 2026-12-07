# Hasil evaluasi asisten

Dibuat otomatis oleh `python asisten.py`. Jangan diubah manual.

Data: 175 kalimat latih, 77 validasi, 77 uji (termasuk pertanyaan di luar topik). Pembagian per label dengan seed 42.

Parameter terpilih dari data validasi: k = 3, ambang kemiripan = 0,2.

## Perbandingan di data uji

| Metode | Akurasi | Macro F1 |
|---|---|---|
| k-NN (TF-IDF) | 79,2% | 79,4% |
| Baseline kata kunci | 76,6% | 77,7% |
| Baseline label terbanyak | 11,7% | 2,6% |

## Per label (k-NN, data uji)

| Label | Precision | Recall | F1 | Jumlah |
|---|---|---|---|---|
| prediksi | 77,8% | 87,5% | 82,4% | 8 |
| perlu_beli | 63,6% | 87,5% | 73,7% | 8 |
| stok | 87,5% | 87,5% | 87,5% | 8 |
| akurasi | 80,0% | 100,0% | 88,9% | 8 |
| alasan | 88,9% | 88,9% | 88,9% | 9 |
| cara_pakai | 63,6% | 77,8% | 70,0% | 9 |
| cek_data | 83,3% | 55,6% | 66,7% | 9 |
| di_luar | 92,3% | 66,7% | 77,4% | 18 |

## Confusion matrix (baris = label sebenarnya, kolom = tebakan)

| | prediksi | perlu_beli | stok | akurasi | alasan | cara_pakai | cek_data | di_luar |
|---|---|---|---|---|---|---|---|---|
| prediksi | 7 | 0 | 0 | 0 | 1 | 0 | 0 | 0 |
| perlu_beli | 0 | 7 | 1 | 0 | 0 | 0 | 0 | 0 |
| stok | 0 | 1 | 7 | 0 | 0 | 0 | 0 | 0 |
| akurasi | 0 | 0 | 0 | 8 | 0 | 0 | 0 | 0 |
| alasan | 0 | 0 | 0 | 0 | 8 | 1 | 0 | 0 |
| cara_pakai | 0 | 1 | 0 | 0 | 0 | 7 | 1 | 0 |
| cek_data | 1 | 2 | 0 | 0 | 0 | 0 | 5 | 1 |
| di_luar | 1 | 0 | 0 | 2 | 0 | 3 | 0 | 12 |

## Kalimat uji yang salah ditebak

- "bagaimana cara hitung prediksi produk": seharusnya alasan, ditebak cara_pakai
- "barang kedaluwarsa dicatat bagaimana": seharusnya cara_pakai, ditebak cek_data
- "bagaimana cara tambah stok barang datang": seharusnya cara_pakai, ditebak perlu_beli
- "barang yang tidak terjual sebulan": seharusnya cek_data, ditebak prediksi
- "ada yang perlu dicek": seharusnya cek_data, ditebak perlu_beli
- "apa yang harus saya perhatikan hari ini": seharusnya cek_data, ditebak perlu_beli
- "peringatan hari ini apa saja": seharusnya cek_data, ditebak di_luar
- "cara masak rendang": seharusnya di_luar, ditebak cara_pakai
- "kirim pesan ke istri saya": seharusnya di_luar, ditebak akurasi
- "cara mengurus ktp": seharusnya di_luar, ditebak cara_pakai
- "cara bikin kopi enak": seharusnya di_luar, ditebak cara_pakai
- "hitung pajak penghasilan": seharusnya di_luar, ditebak akurasi
- "hari libur nasional bulan depan": seharusnya di_luar, ditebak prediksi
- "isi stok apa dulu": seharusnya perlu_beli, ditebak stok
- "angka prediksi produk berapa": seharusnya prediksi, ditebak alasan
- "jumlah stok semua barang": seharusnya stok, ditebak perlu_beli

## Pemeriksaan penjualan tidak wajar (z-score) di data demo

Setiap penjualan dibandingkan dengan penjualan 56 hari sebelumnya (minimal 8 catatan). Alarm palsu dihitung dari data demo apa adanya. Deteksi dihitung dengan membuat setiap penjualan seolah salah ketik kelebihan satu angka nol (10 kali lipat).

| Batas z-score | Penjualan dinilai | Alarm palsu | Salah ketik terdeteksi |
|---|---|---|---|
| 2,0 | 4096 | 4,4% | 100,0% |
| 2,5 | 4096 | 2,2% | 100,0% |
| 3,0 | 4096 | 1,1% | 100,0% |
| 3,5 | 4096 | 0,4% | 100,0% |
