"""Asisten ForecastStock: klasifikasi maksud pertanyaan dengan TF-IDF dan k-NN.

Script ini melatih dan mengevaluasi model, lalu menyimpannya sebagai JSON
yang dibaca aplikasi Laravel. Angka jawaban tidak berasal dari sini; aplikasi
mengambilnya dari hasil prediksi dan stok di database.
"""

import csv
import json
import math
import os
import random
import re
import sys
from collections import Counter
from datetime import date, timedelta

HERE = os.path.dirname(os.path.abspath(__file__))
DATASET_PATH = os.path.join(HERE, "intents.json")
MODEL_PATH = os.path.join(HERE, "..", "..", "backend", "resources", "asisten", "model.json")
EXPECTED_PATH = os.path.join(HERE, "expected_intents.csv")
REPORT_PATH = os.path.join(HERE, "hasil_evaluasi.md")
SALES_PATH = os.path.join(HERE, "..", "forecast", "sample_sales.csv")

LABELS = ["prediksi", "perlu_beli", "stok", "akurasi", "alasan", "cara_pakai", "cek_data"]
UNKNOWN = "di_luar"
EVAL_LABELS = LABELS + [UNKNOWN]
K_OPTIONS = [1, 3, 5, 7]
THRESHOLD_OPTIONS = [round(i * 0.05, 2) for i in range(13)]
SEED = 42
DIGITS = 6

# Kata yang memang berakhiran -nya, bukan kata ganti.
NYA_KATA_DASAR = {"hanya", "punya", "tanya", "bertanya", "ditanya", "menanya", "karunya", "senya"}

KEYWORDS = [
    ("alasan", ["kenapa", "alasan", "penyebab", "kok"]),
    ("akurasi", ["akurasi", "mape", "tepat", "dipercaya"]),
    ("cara_pakai", ["cara", "bagaimana", "tutorial", "langkah"]),
    ("cek_data", ["cek", "periksa", "salah", "aneh", "peringatan"]),
    ("perlu_beli", ["beli", "dibeli", "belanja", "restock", "pesan"]),
    ("stok", ["stok", "sisa", "habis", "tinggal", "persediaan"]),
    ("prediksi", ["prediksi", "laku", "terjual"]),
]


def load_dataset(path=DATASET_PATH):
    with open(path, encoding="utf-8") as f:
        return json.load(f)


def normalize(text, kamus, stopwords=()):
    """Huruf kecil, buang tanda baca, buang akhiran -nya, ganti singkatan, lalu buang stopword."""
    tokens = []
    for word in re.sub(r"[^a-z0-9]+", " ", text.lower()).split():
        if word.endswith("nya") and len(word) > 5 and word not in NYA_KATA_DASAR:
            word = word[:-3]
        tokens.extend(t for t in kamus.get(word, word).split() if t not in stopwords)
    return tokens


def build_model(samples):
    """samples: list of (tokens, label). TF-IDF dengan idf = ln((1+N)/(1+df)) + 1."""
    vocab = sorted({t for tokens, _ in samples for t in tokens})
    index = {term: i for i, term in enumerate(vocab)}
    n = len(samples)
    df = Counter(t for tokens, _ in samples for t in set(tokens))
    idf = [round(math.log((1 + n) / (1 + df[term])) + 1, DIGITS) for term in vocab]
    model = {"vocab": vocab, "idf": idf, "contoh": []}
    model["_index"] = index
    for tokens, label in samples:
        vec = vectorize(tokens, model)
        model["contoh"].append({"label": label, "vektor": [[i, vec[i]] for i in sorted(vec)]})
    del model["_index"]
    return model


def _index(model):
    return model.get("_index") or {term: i for i, term in enumerate(model["vocab"])}


def vectorize(tokens, model):
    index = _index(model)
    counts = Counter(index[t] for t in tokens if t in index)
    weights = {i: c * model["idf"][i] for i, c in counts.items()}
    norm = math.sqrt(sum(w * w for w in weights.values()))
    if norm == 0:
        return {}
    return {i: round(w / norm, DIGITS) for i, w in weights.items()}


def neighbors(vec, model):
    """Kemiripan cosine ke setiap contoh, urut dari yang paling mirip."""
    scores = []
    for pos, sample in enumerate(model["contoh"]):
        sim = sum(vec.get(i, 0.0) * w for i, w in sample["vektor"])
        scores.append((round(sim, DIGITS), pos))
    scores.sort(key=lambda s: (-s[0], s[1]))
    return scores


def predict(tokens, model, k, threshold):
    """Kembalikan (label, kemiripan tertinggi). Di bawah ambang dianggap di luar topik."""
    vec = vectorize(tokens, model)
    if not vec:
        return UNKNOWN, 0.0
    nearest = neighbors(vec, model)[:k]
    top = nearest[0][0]
    if top < threshold:
        return UNKNOWN, top
    votes = {}
    for sim, pos in nearest:
        label = model["contoh"][pos]["label"]
        count, total = votes.get(label, (0, 0.0))
        votes[label] = (count + 1, round(total + sim, DIGITS))
    best = sorted(votes.items(), key=lambda v: (-v[1][0], -v[1][1], v[0]))[0][0]
    return best, top


def split(data, seed=SEED):
    """Bagi per label: 60% latih, 20% validasi, 20% uji. di_luar hanya untuk validasi dan uji."""
    rng = random.Random(seed)
    train, val, test = [], [], []
    for label in sorted({d["label"] for d in data}):
        items = [d for d in data if d["label"] == label]
        rng.shuffle(items)
        if label == UNKNOWN:
            half = len(items) // 2
            val += items[:half]
            test += items[half:]
            continue
        n_val = round(len(items) * 0.2)
        n_test = round(len(items) * 0.2)
        val += items[:n_val]
        test += items[n_val:n_val + n_test]
        train += items[n_val + n_test:]
    return train, val, test


def metrics(y_true, y_pred, labels):
    per_label = {}
    for label in labels:
        tp = sum(t == label and p == label for t, p in zip(y_true, y_pred))
        predicted = sum(p == label for p in y_pred)
        actual = sum(t == label for t in y_true)
        precision = tp / predicted if predicted else 0.0
        recall = tp / actual if actual else 0.0
        f1 = 2 * precision * recall / (precision + recall) if precision + recall else 0.0
        per_label[label] = {"precision": precision, "recall": recall, "f1": f1, "support": actual}
    accuracy = sum(t == p for t, p in zip(y_true, y_pred)) / len(y_true)
    macro_f1 = sum(v["f1"] for v in per_label.values()) / len(labels)
    return {"accuracy": accuracy, "macro_f1": macro_f1, "per_label": per_label}


def confusion(y_true, y_pred, labels):
    """Baris = label sebenarnya, kolom = tebakan."""
    pos = {label: i for i, label in enumerate(labels)}
    matrix = [[0] * len(labels) for _ in labels]
    for t, p in zip(y_true, y_pred):
        matrix[pos[t]][pos[p]] += 1
    return matrix


def keyword_baseline(tokens):
    """Pembanding sederhana: label pertama yang kata kuncinya muncul."""
    for label, words in KEYWORDS:
        if any(w in tokens for w in words):
            return label
    return UNKNOWN


def unique(dataset):
    """Kalimat yang sama setelah dinormalisasi cukup dipakai sekali, supaya tidak ada di data latih dan uji sekaligus."""
    seen = set()
    result = []
    for d in dataset["data"]:
        key = " ".join(normalize(d["teks"], dataset["kamus"], dataset["stopword"]))
        if key not in seen:
            seen.add(key)
            result.append(d)
    return result


# Aturan penjualan tidak wajar, sama dengan DataCheckService di aplikasi.
BASELINE_DAYS = 56
MIN_BASELINE_RECORDS = 8
LIMIT_OPTIONS = [2.0, 2.5, 3.0, 3.5]


def zscore(quantity, baseline):
    if len(baseline) < MIN_BASELINE_RECORDS:
        return None
    mean = sum(baseline) / len(baseline)
    std = max(1.0, math.sqrt(sum((q - mean) ** 2 for q in baseline) / len(baseline)))
    return (quantity - mean) / std


def anomaly_flags(history, day, quantity, limit):
    """history: list of (tanggal, jumlah) satu produk. Baseline = 56 hari sebelum tanggal itu."""
    start = (date.fromisoformat(day) - timedelta(days=BASELINE_DAYS)).isoformat()
    baseline = [q for d, q in history if start <= d < day]
    z = zscore(quantity, baseline)
    return z is not None and z > limit


def evaluate_anomaly(path=SALES_PATH):
    """Alarm palsu = penjualan asli yang ditandai. Terdeteksi = penjualan yang dibuat salah ketik
    (kelebihan satu angka nol, jadi 10 kali lipat) dan berhasil ditandai."""
    products = {}
    with open(path, encoding="utf-8") as f:
        for row in csv.DictReader(f):
            products.setdefault(row["sku"], []).append((row["date"], int(row["quantity"])))
    results = []
    for limit in LIMIT_OPTIONS:
        checked = alarms = typos = caught = 0
        for history in products.values():
            history.sort()
            for day, quantity in history:
                start = (date.fromisoformat(day) - timedelta(days=BASELINE_DAYS)).isoformat()
                baseline = [q for d, q in history if start <= d < day]
                if len(baseline) < MIN_BASELINE_RECORDS:
                    continue
                checked += 1
                alarms += zscore(quantity, baseline) > limit
                if quantity > 0:
                    typos += 1
                    caught += zscore(quantity * 10, baseline) > limit
        results.append({"limit": limit, "checked": checked, "false_alarm": alarms / checked, "detected": caught / typos})
    return results


def _samples(items, dataset):
    return [(normalize(d["teks"], dataset["kamus"], dataset["stopword"]), d["label"]) for d in items]


def select_params(train, val):
    """Pilih k dan ambang dengan macro F1 terbaik di data validasi.
    Kalau ada beberapa ambang yang sama baiknya, dipilih yang di tengah supaya tidak di tepi."""
    model = build_model(train)
    grid = []
    for k in K_OPTIONS:
        for t in THRESHOLD_OPTIONS:
            pred = [predict(tokens, model, k, t)[0] for tokens, _ in val]
            grid.append((k, t, metrics([l for _, l in val], pred, EVAL_LABELS)["macro_f1"]))
    best = max(score for _, _, score in grid)
    best_k = min(k for k, _, score in grid if score == best)
    ties = [t for k, t, score in grid if k == best_k and score == best]
    return best_k, ties[(len(ties) - 1) // 2], grid


def run():
    dataset = load_dataset()
    train, val, test = split(unique(dataset))
    train_s, val_s, test_s = _samples(train, dataset), _samples(val, dataset), _samples(test, dataset)

    k, threshold, grid = select_params(train_s, val_s)
    final = build_model(train_s + [s for s in val_s if s[1] != UNKNOWN])

    y_true = [l for _, l in test_s]
    knn = [predict(tokens, final, k, threshold)[0] for tokens, _ in test_s]
    keyword = [keyword_baseline(tokens) for tokens, _ in test_s]
    majority_label = Counter(l for _, l in train_s).most_common(1)[0][0]
    majority = [majority_label] * len(test_s)

    model = {
        "keterangan": "Dibuat oleh scripts/asisten/asisten.py dari intents.json. Jangan diubah manual.",
        "k": k,
        "ambang": threshold,
        "label": LABELS,
        "kamus": dataset["kamus"],
        "stopword": dataset["stopword"],
        "satuan": dataset["satuan"],
        **final,
    }
    return {
        "model": model,
        "k": k,
        "threshold": threshold,
        "grid": grid,
        "counts": {"latih": len(train_s), "validasi": len(val_s), "uji": len(test_s)},
        "test": {
            "knn": metrics(y_true, knn, EVAL_LABELS),
            "kata_kunci": metrics(y_true, keyword, EVAL_LABELS),
            "mayoritas": metrics(y_true, majority, EVAL_LABELS),
        },
        "confusion": confusion(y_true, knn, EVAL_LABELS),
        "test_rows": [(d["teks"], t, p) for d, (_, t), p in zip(test, test_s, knn)],
        "anomaly": evaluate_anomaly(),
    }


def write_expected(path, model, dataset):
    """Tebakan untuk semua contoh kalimat, dipakai test PHP untuk memastikan hasilnya sama."""
    with open(path, "w", newline="", encoding="utf-8") as f:
        writer = csv.writer(f)
        writer.writerow(["teks", "label", "kemiripan"])
        for d in dataset["data"]:
            label, sim = predict(normalize(d["teks"], dataset["kamus"], dataset["stopword"]), model, model["k"], model["ambang"])
            writer.writerow([d["teks"], label, f"{sim:.6f}"])


def _pct(x):
    return f"{x * 100:.1f}%".replace(".", ",")


def write_report(path, hasil):
    lines = [
        "# Hasil evaluasi asisten",
        "",
        "Dibuat otomatis oleh `python asisten.py`. Jangan diubah manual.",
        "",
        f"Data: {hasil['counts']['latih']} kalimat latih, {hasil['counts']['validasi']} validasi, "
        f"{hasil['counts']['uji']} uji (termasuk pertanyaan di luar topik). Pembagian per label dengan seed {SEED}.",
        "",
        f"Parameter terpilih dari data validasi: k = {hasil['k']}, ambang kemiripan = {str(hasil['threshold']).replace('.', ',')}.",
        "",
        "## Perbandingan di data uji",
        "",
        "| Metode | Akurasi | Macro F1 |",
        "|---|---|---|",
    ]
    names = {"knn": "k-NN (TF-IDF)", "kata_kunci": "Baseline kata kunci", "mayoritas": "Baseline label terbanyak"}
    for key, name in names.items():
        m = hasil["test"][key]
        lines.append(f"| {name} | {_pct(m['accuracy'])} | {_pct(m['macro_f1'])} |")
    lines += ["", "## Per label (k-NN, data uji)", "", "| Label | Precision | Recall | F1 | Jumlah |", "|---|---|---|---|---|"]
    for label in EVAL_LABELS:
        m = hasil["test"]["knn"]["per_label"][label]
        lines.append(f"| {label} | {_pct(m['precision'])} | {_pct(m['recall'])} | {_pct(m['f1'])} | {m['support']} |")
    lines += ["", "## Confusion matrix (baris = label sebenarnya, kolom = tebakan)", ""]
    lines.append("| | " + " | ".join(EVAL_LABELS) + " |")
    lines.append("|---" * (len(EVAL_LABELS) + 1) + "|")
    for label, row in zip(EVAL_LABELS, hasil["confusion"]):
        lines.append(f"| {label} | " + " | ".join(str(v) for v in row) + " |")
    wrong = [(teks, t, p) for teks, t, p in hasil["test_rows"] if t != p]
    lines += ["", "## Kalimat uji yang salah ditebak", ""]
    lines += [f"- \"{teks}\": seharusnya {t}, ditebak {p}" for teks, t, p in wrong] or ["Tidak ada."]
    lines += [
        "",
        "## Pemeriksaan penjualan tidak wajar (z-score) di data demo",
        "",
        "Setiap penjualan dibandingkan dengan penjualan 56 hari sebelumnya (minimal 8 catatan). Alarm palsu dihitung dari data demo apa adanya. "
        "Deteksi dihitung dengan membuat setiap penjualan seolah salah ketik kelebihan satu angka nol (10 kali lipat).",
        "",
        "| Batas z-score | Penjualan dinilai | Alarm palsu | Salah ketik terdeteksi |",
        "|---|---|---|---|",
    ]
    for r in hasil["anomaly"]:
        lines.append(f"| {str(r['limit']).replace('.', ',')} | {r['checked']} | {_pct(r['false_alarm'])} | {_pct(r['detected'])} |")
    with open(path, "w", encoding="utf-8") as f:
        f.write("\n".join(lines) + "\n")


def main(argv):
    hasil = run()
    os.makedirs(os.path.dirname(MODEL_PATH), exist_ok=True)
    with open(MODEL_PATH, "w", encoding="utf-8") as f:
        json.dump(hasil["model"], f, ensure_ascii=False, separators=(",", ":"))
    write_expected(EXPECTED_PATH, hasil["model"], load_dataset())
    write_report(REPORT_PATH, hasil)
    m = hasil["test"]["knn"]
    print(f"k = {hasil['k']}, ambang = {hasil['threshold']}")
    print(f"Akurasi uji {_pct(m['accuracy'])}, macro F1 {_pct(m['macro_f1'])}")
    print(f"Model disimpan di {os.path.normpath(MODEL_PATH)}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
