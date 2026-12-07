# Script Python Asisten

Melatih dan mengevaluasi model penebak maksud pertanyaan untuk asisten ForecastStock: TF-IDF dan k-Nearest Neighbor, ditulis dengan Python murni tanpa library tambahan. Hasilnya disimpan di `backend/resources/asisten/model.json` dan dipakai `IntentClassifier` di Laravel. Script ini **tidak di-hosting**.

Asisten tidak menghitung angka sendiri. Model ini hanya menentukan jenis pertanyaan, sedangkan angkanya diambil aplikasi dari hitungan Trend Moment yang sama dengan halaman Prediksi dan Rekomendasi Stok. Alasannya ada di ADR-012.

## File

| File | Isi |
|---|---|
| `intents.json` | Contoh pertanyaan per jenis (7 jenis ditambah `di_luar` untuk menguji pertanyaan di luar topik), kamus singkatan, stopword, dan daftar satuan |
| `asisten.py` | Normalisasi teks, TF-IDF, k-NN, pembagian data latih, validasi, dan uji, pemilihan k dan ambang, evaluasi (akurasi, precision, recall, F1, confusion matrix, baseline), evaluasi z-score di data demo, lalu menyimpan model |
| `hasil_evaluasi.md` | Laporan evaluasi, dibuat otomatis |
| `expected_intents.csv` | Tebakan untuk semua contoh kalimat. Dipakai PHPUnit untuk memastikan hasil PHP sama dengan Python |
| `tests/test_asisten.py` | 29 unit test PyTest |

## Menjalankan

Memakai virtual environment yang sama dengan `scripts/forecast` (isinya hanya pytest):

```powershell
cd scripts/asisten
..\forecast\.venv\Scripts\python asisten.py              # latih, evaluasi, simpan model
..\forecast\.venv\Scripts\python -m pytest -v            # 29 test
```

## Menambah pertanyaan yang belum dipahami

1. Lihat pertanyaan yang belum dipahami di tabel `chat_logs` (`intent = 'di_luar'`), atau pertanyaan yang jawabannya salah jenis.
2. Tambahkan contoh kalimatnya di `intents.json` dengan label yang benar. Nama barang ditulis sebagai kata `produk`.
3. Kalau ada singkatan baru, tambahkan di `kamus`.
4. Jalankan `asisten.py`, lalu baca `hasil_evaluasi.md`. Pastikan k-NN tetap lebih baik dari baseline.
5. Jalankan PyTest dan `php artisan test`. Kalau model lupa dilatih ulang, test `test_model_tersimpan_sama_dengan_hasil_latih_ulang` gagal.
6. Commit `intents.json`, `model.json`, `expected_intents.csv`, dan `hasil_evaluasi.md` bersama-sama.

Menambah jenis pertanyaan baru butuh dua langkah: tambah labelnya di `LABELS` pada `asisten.py`, lalu tambah jawabannya di `AssistantService.php`.

## Kenapa tidak memakai scikit-learn

RPS menyebut scikit-learn dan Jupyter Notebook sebagai media. Keduanya sudah dicoba, tetapi Smart App Control di laptop pengembang memblokir DLL numpy. TF-IDF dan k-NN ditulis sendiri dengan rumus yang sama dengan `TfidfVectorizer` bawaan scikit-learn (idf = ln((1 + N) / (1 + df)) + 1, vektor dinormalkan) dan dites. Karena ditulis sendiri, hasilnya juga mudah disamakan dengan PHP.
