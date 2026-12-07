import json
import math

import pytest

import asisten

KAMUS = {"brp": "berapa", "yg": "yang", "dong": "", "minggdepan": "minggu depan", "akurasinya": "akurasi"}


def test_normalize_huruf_kecil_dan_tanda_baca():
    assert asisten.normalize("Berapa PREDIKSI, Gula?!", {}) == ["berapa", "prediksi", "gula"]


def test_normalize_memakai_kamus_singkatan():
    assert asisten.normalize("brp yg laku dong", KAMUS) == ["berapa", "yang", "laku"]


def test_normalize_kamus_boleh_berisi_dua_kata():
    assert asisten.normalize("prediksi minggdepan", KAMUS) == ["prediksi", "minggu", "depan"]


def test_normalize_akhiran_nya_dibuang():
    assert asisten.normalize("stoknya prediksinya", {}) == ["stok", "prediksi"]


def test_normalize_akhiran_nya_tidak_merusak_kata_dasar():
    assert asisten.normalize("hanya punya tanya", {}) == ["hanya", "punya", "tanya"]


def test_normalize_akhiran_nya_lalu_kamus():
    assert asisten.normalize("akurasinya", KAMUS) == ["akurasi"]


def test_normalize_membuang_stopword():
    assert asisten.normalize("berapa stok yang tinggal", {}, {"berapa", "yang"}) == ["stok", "tinggal"]


def test_normalize_stopword_dicek_setelah_kamus():
    assert asisten.normalize("brp stok", KAMUS, {"berapa"}) == ["stok"]


def test_idf_memakai_rumus_smooth():
    model = asisten.build_model([(["a", "b"], "x"), (["a"], "y")])
    idf = dict(zip(model["vocab"], model["idf"]))
    assert idf["a"] == pytest.approx(math.log(3 / 3) + 1)
    assert idf["b"] == pytest.approx(math.log(3 / 2) + 1)


def test_vektor_panjangnya_satu():
    model = asisten.build_model([(["a", "b", "b"], "x"), (["a"], "y")])
    vec = asisten.vectorize(["a", "b", "b"], model)
    assert math.sqrt(sum(w * w for w in vec.values())) == pytest.approx(1.0)


def test_kata_yang_tidak_dikenal_diabaikan():
    model = asisten.build_model([(["a"], "x")])
    assert asisten.vectorize(["zzz"], model) == {}


def test_predict_mengambil_tetangga_terdekat():
    model = asisten.build_model([
        (["stok", "habis"], "stok"),
        (["stok", "sisa"], "stok"),
        (["prediksi", "laku"], "prediksi"),
    ])
    label, sim = asisten.predict(["stok", "sisa"], model, k=1, threshold=0.1)
    assert label == "stok"
    assert sim == pytest.approx(1.0)


def test_predict_voting_mayoritas():
    model = asisten.build_model([
        (["a", "b"], "x"),
        (["a", "c"], "y"),
        (["a", "d"], "y"),
    ])
    label, _ = asisten.predict(["a"], model, k=3, threshold=0.0)
    assert label == "y"


def test_predict_di_bawah_ambang_jadi_di_luar():
    model = asisten.build_model([(["stok", "habis"], "stok"), (["prediksi"], "prediksi")])
    assert asisten.predict(["resep", "nasi"], model, k=1, threshold=0.2) == ("di_luar", 0.0)
    label, sim = asisten.predict(["stok", "resep", "nasi", "goreng"], model, k=1, threshold=0.9)
    assert label == "di_luar"
    assert 0 < sim < 0.9


def test_split_stratified_tetap_dan_tidak_tumpang_tindih():
    data = [{"teks": f"kalimat {i}", "label": "a" if i < 10 else "b"} for i in range(20)]
    train, val, test = asisten.split(data, seed=1)
    assert asisten.split(data, seed=1) == (train, val, test)
    teks = [d["teks"] for d in train + val + test]
    assert sorted(teks) == sorted(d["teks"] for d in data)
    assert [d["label"] for d in val].count("a") == 2
    assert [d["label"] for d in test].count("b") == 2


def test_split_di_luar_tidak_masuk_data_latih():
    data = [{"teks": f"luar {i}", "label": "di_luar"} for i in range(6)]
    train, val, test = asisten.split(data, seed=1)
    assert train == []
    assert len(val) == 3 and len(test) == 3


def test_metrics_precision_recall_f1():
    hasil = asisten.metrics(["a", "a", "b", "b"], ["a", "b", "b", "b"], ["a", "b"])
    assert hasil["accuracy"] == pytest.approx(0.75)
    assert hasil["per_label"]["a"]["precision"] == pytest.approx(1.0)
    assert hasil["per_label"]["a"]["recall"] == pytest.approx(0.5)
    assert hasil["per_label"]["b"]["precision"] == pytest.approx(2 / 3)
    assert hasil["per_label"]["b"]["f1"] == pytest.approx(0.8)
    assert hasil["macro_f1"] == pytest.approx((2 / 3 + 0.8) / 2)


def test_metrics_label_tanpa_tebakan_bernilai_nol():
    hasil = asisten.metrics(["a", "b"], ["a", "a"], ["a", "b"])
    assert hasil["per_label"]["b"] == {"precision": 0.0, "recall": 0.0, "f1": 0.0, "support": 1}


def test_confusion_matrix():
    assert asisten.confusion(["a", "a", "b"], ["a", "b", "b"], ["a", "b"]) == [[1, 1], [0, 1]]


def test_baseline_kata_kunci():
    assert asisten.keyword_baseline(["kenapa", "stok", "turun"]) == "alasan"
    assert asisten.keyword_baseline(["stok", "gula"]) == "stok"
    assert asisten.keyword_baseline(["resep", "nasi"]) == "di_luar"


def test_dataset_asli_lengkap_dan_tidak_bertentangan():
    dataset = asisten.load_dataset()
    labels = {d["label"] for d in dataset["data"]}
    assert labels == set(asisten.LABELS) | {"di_luar"}
    seen = {}
    for d in dataset["data"]:
        key = " ".join(asisten.normalize(d["teks"], dataset["kamus"], dataset["stopword"]))
        assert seen.setdefault(key, d["label"]) == d["label"], f"'{d['teks']}' punya dua label"
    for label in asisten.LABELS:
        assert sum(d["label"] == label for d in asisten.unique(dataset)) >= 20


def test_unique_membuang_kalimat_kembar_setelah_normalisasi():
    dataset = {"kamus": {"brp": "berapa"}, "stopword": ["berapa"], "data": [
        {"teks": "stok berapa", "label": "stok"},
        {"teks": "brp stok", "label": "stok"},
        {"teks": "stok habis", "label": "stok"},
    ]}
    assert [d["teks"] for d in asisten.unique(dataset)] == ["stok berapa", "stok habis"]


def test_tidak_ada_kalimat_sama_di_latih_dan_uji():
    dataset = asisten.load_dataset()
    train, val, test = asisten.split(asisten.unique(dataset))
    norm = lambda items: {" ".join(asisten.normalize(d["teks"], dataset["kamus"], dataset["stopword"])) for d in items}
    assert not norm(train) & norm(test)
    assert not norm(train) & norm(val)


def test_model_tersimpan_sama_dengan_hasil_latih_ulang():
    # Kalau gagal, intents.json sudah berubah tapi model belum dilatih ulang: jalankan python asisten.py
    hasil = asisten.run()
    with open(asisten.MODEL_PATH, encoding="utf-8") as f:
        assert json.load(f) == hasil["model"]


def test_evaluasi_tidak_lebih_buruk_dari_baseline():
    hasil = asisten.run()
    assert hasil["test"]["knn"]["accuracy"] > hasil["test"]["kata_kunci"]["accuracy"]
    assert hasil["test"]["knn"]["accuracy"] > hasil["test"]["mayoritas"]["accuracy"]


def test_zscore_memakai_simpangan_baku_minimal_satu():
    assert asisten.zscore(14, [10] * 10) == pytest.approx(4.0)
    assert asisten.zscore(13, [8, 12] * 5) == pytest.approx(1.5)


def test_zscore_butuh_minimal_delapan_catatan():
    assert asisten.zscore(100, [10] * 7) is None


def test_anomali_hanya_memakai_56_hari_sebelumnya():
    history = [("2026-01-01", 500)] + [(f"2026-03-{d:02d}", 10) for d in range(1, 11)]
    flags = asisten.anomaly_flags(history, "2026-03-11", 14, limit=3.0)
    assert flags is True


def test_evaluasi_anomali_di_data_demo():
    hasil = asisten.evaluate_anomaly()
    tiga = next(r for r in hasil if r["limit"] == 3.0)
    assert tiga["checked"] > 1000
    assert 0 <= tiga["false_alarm"] <= 1
    assert 0 <= tiga["detected"] <= 1
