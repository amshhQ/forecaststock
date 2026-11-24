import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Link } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import { Button, Card, Empty, ErrorMessage, InfoLink, InfoTip, LinkButton, Loading, PageHeader, Table, td, th } from '../components/ui'
import { addDays, formatDate, formatNumber, formatWeek, mapeLabel, todayDate, weekLabel } from '../lib/format'
import { useAuthStore } from '../stores/authStore'

const STATUS_TILES = [
  ['perlu_restock', 'Perlu restock', 'Belum cukup untuk seminggu'],
  ['berlebih', 'Stok berlebih', 'Cukup untuk lebih dari 2 minggu'],
  ['aman', 'Stok aman', 'Cukup untuk seminggu'],
  ['data_kurang', 'Data kurang', 'Riwayat kurang dari 2 minggu'],
]

const INFO = {
  from: ['Semua angka dihitung otomatis dari data produk, stok, dan penjualan, tidak ada yang diketik manual.'],
  needs: ['Produk butuh penjualan minimal 2 minggu. Kalau belum, statusnya Data kurang.'],
  how: ['Klik nama produk untuk melihat grafik dan rincian hitungannya.', 'Peringatan stok menipis muncul kalau stok sudah sama atau di bawah stok minimum. Klik barangnya untuk mencatat barang masuk.'],
  note: ['Status di halaman ini dihitung tanpa skenario. Pengaruh skenario dilihat di Rekomendasi Stok.'],
}

async function buildReport(user, d, items) {
  const { STYLE, buildXlsx } = await import('../lib/xlsx')
  const today = todayDate()
  const week = items.find((r) => r.forecast)?.forecast.week_start
  const statusLabel = Object.fromEntries(STATUS_TILES.map(([key, label]) => [key, label]))
  const info = (label, value) => [[label, STYLE.bold], [value, typeof value === 'number' ? STYLE.num : 0]]
  const summary = [
    [['Laporan Stok dan Prediksi Penjualan', STYLE.title]],
    [],
    info('Toko', user?.store_name ?? user?.name),
    info('Tanggal laporan', formatDate(today)),
    info('Penjualan lengkap sampai', d.last_week ? formatDate(addDays(d.last_week, 6)) : '-'),
    info('Prediksi untuk minggu', week ? formatWeek(week) : '-'),
    [],
    [['Status stok', STYLE.header], ['Jumlah produk', STYLE.header]],
    ...STATUS_TILES.map(([key, label]) => [[label, STYLE[key]], [d.status[key], STYLE.int]]),
    [['Total produk', STYLE.text], [d.total_products, STYLE.int]],
    [['Stok di bawah minimum', STYLE.text], [d.low_stock.length, STYLE.int]],
  ]
  const header = ['SKU', 'Produk', 'Satuan', 'Stok', 'Stok minimum', 'Minggu data', 'Prediksi', 'MAPE', 'Akurasi', 'Target stok', 'Jumlah beli', 'Status', 'Di bawah minimum']
  const products = [
    header.map((h) => [h, STYLE.header]),
    ...items.map((r) => [
      [r.product.sku, STYLE.text],
      [r.product.name, STYLE.text],
      [r.product.unit, STYLE.text],
      [r.product.current_stock, STYLE.int],
      [r.product.min_stock, STYLE.int],
      [r.weeks_of_data, STYLE.int],
      [r.forecast?.value, STYLE.dec],
      [r.accuracy?.mape, STYLE.pct],
      [mapeLabel(r.accuracy?.mape) ?? (r.forecast ? 'belum bisa diukur' : '-'), STYLE.text],
      [r.target_stock, STYLE.int],
      [r.recommended_quantity, STYLE.int],
      [statusLabel[r.status] ?? r.status, STYLE[r.status] ?? STYLE.text],
      [r.product.current_stock <= r.product.min_stock ? 'Ya' : 'Tidak', STYLE.text],
    ]),
  ]
  const blob = buildXlsx([
    { name: 'Ringkasan', cols: [28, 30], rows: summary },
    { name: 'Produk', cols: [11, 26, 10, 9, 11, 10, 11, 10, 17, 11, 11, 15, 12], rows: products, freeze: true, filter: `A1:M${products.length}` },
  ])
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = `laporan-stok-${today}.xlsx`
  link.click()
  URL.revokeObjectURL(url)
}

export default function DashboardPage() {
  const user = useAuthStore((s) => s.user)
  const dashboard = useQuery({ queryKey: ['forecasts', 'dashboard'], queryFn: () => api('/dashboard') })
  const queryClient = useQueryClient()
  const [downloading, setDownloading] = useState(false)

  async function downloadReport() {
    setDownloading(true)
    try {
      const data = await queryClient.fetchQuery({ queryKey: ['forecasts', 'recommendations', ''], queryFn: () => api('/recommendations') })
      await buildReport(user, dashboard.data, data.items)
    } catch (error) {
      toast.error(error.message)
    } finally {
      setDownloading(false)
    }
  }

  if (dashboard.isPending) return <Loading label="Menyiapkan ringkasan…" />
  if (dashboard.isError) return <ErrorMessage error={dashboard.error} onRetry={() => dashboard.refetch()} />

  const d = dashboard.data
  const nextWeek = d.top_forecasts[0]?.forecast.week_start
  const lastDay = d.last_week ? addDays(d.last_week, 6) : null
  const summary = [`${d.total_products} produk.`]
  if (lastDay) summary.push(`Penjualan sudah lengkap sampai ${formatDate(lastDay)}${nextWeek ? `, jadi prediksi dibuat untuk ${weekLabel(nextWeek)}` : ''}.`)

  if (d.total_products === 0) {
    return (
      <>
        <PageHeader title={`Halo, ${user?.name ?? ''}`} description="Belum ada data untuk diringkas." />
        <Empty title="Mulai dari menambah produk" action={<LinkButton to="/produk?form=baru">Tambah produk</LinkButton>}>
          Urutannya: tambah produk, catat atau impor penjualan, lalu buka halaman Prediksi dan Rekomendasi Stok.
        </Empty>
      </>
    )
  }

  return (
    <>
      <PageHeader
        title={`Halo, ${user?.name ?? ''}`}
        description={summary.join(' ')}
        info={INFO}
        actions={
          <Button variant="secondary" onClick={downloadReport} disabled={downloading}>
            {downloading ? 'Menyiapkan laporan…' : 'Download Report'}
          </Button>
        }
      />

      {d.low_stock.length > 0 && (
        <section className="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4" aria-labelledby="stok-menipis">
          <h2 id="stok-menipis" className="font-semibold text-amber-900">
            Stok di bawah batas minimum
          </h2>
          <p className="mt-0.5 text-sm text-amber-900">
            {d.low_stock.length === 1 ? '1 barang' : `${d.low_stock.length} barang`} sudah mencapai atau berada di bawah stok minimum.
          </p>
          <ul className="mt-2 flex flex-wrap gap-2">
            {d.low_stock.map((p) => (
              <li key={p.id}>
                <Link to={`/produk?stok=${p.id}`} className="inline-block rounded-lg bg-white px-3 py-1.5 text-sm text-stone-800 ring-1 ring-amber-200 hover:ring-amber-400">
                  <span className="font-medium">{p.name}</span>
                  <span className="text-stone-600">
                    {' '}
                    stok {formatNumber(p.current_stock)} {p.unit}, minimum {formatNumber(p.min_stock)}
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {STATUS_TILES.map(([key, label, note]) => (
          <Card key={key} className="p-4">
            <p className="text-sm text-stone-600">{label}</p>
            <p className="mt-1 text-3xl font-semibold text-stone-900">{d.status[key]}</p>
            <p className="mt-1.5 text-xs text-stone-500">{note}</p>
          </Card>
        ))}
      </div>

      <div className="grid gap-6 lg:grid-cols-2">
        <section>
          <div className="mb-2 flex items-center gap-1">
            <h2 className="font-semibold text-stone-800">Prediksi tertinggi</h2>
            <InfoTip label="Asal data prediksi tertinggi">
              5 produk dengan prediksi terbesar dari halaman <InfoLink to="/prediksi">Prediksi Trend Moment</InfoLink>. Prediksinya dihitung dari Penjualan tiap produk.
            </InfoTip>
          </div>
          {d.top_forecasts.length === 0 ? (
            <Empty title="Belum ada prediksi">Catat penjualan minimal 2 minggu untuk tiap produk.</Empty>
          ) : (
            <Table>
              <thead className="bg-stone-50">
                <tr>
                  <th className={th}>Produk</th>
                  <th className={`${th} text-right`}>Prediksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {d.top_forecasts.map((r) => (
                  <tr key={r.product.id}>
                    <td className={td}>
                      <Link to={`/prediksi/${r.product.id}`} className="font-medium text-teal-800 hover:underline">
                        {r.product.name}
                      </Link>
                    </td>
                    <td className={`${td} text-right`}>
                      {formatNumber(r.forecast.value)} <span className="text-stone-500">{r.product.unit}</span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </Table>
          )}
        </section>

        <section>
          <div className="mb-2 flex items-center gap-1">
            <h2 className="font-semibold text-stone-800">Perlu restock</h2>
            <InfoTip label="Asal data perlu restock" align="right">
              Stok diambil dari <InfoLink to="/produk">Produk & Stok</InfoLink>. Jumlah tambah adalah target stok dikurangi stok tercatat. Setelah barang datang, catat lewat tombol Stok (barang masuk) supaya produk hilang dari daftar ini.
            </InfoTip>
          </div>
          {d.needs_restock.length === 0 ? (
            <Card>Semua stok masih cukup untuk seminggu.</Card>
          ) : (
            <Table>
              <thead className="bg-stone-50">
                <tr>
                  <th className={th}>Produk</th>
                  <th className={`${th} text-right`}>Stok</th>
                  <th className={`${th} text-right`}>Tambah</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {d.needs_restock.map((r) => (
                  <tr key={r.product.id}>
                    <td className={td}>{r.product.name}</td>
                    <td className={`${td} text-right`}>{formatNumber(r.product.current_stock)}</td>
                    <td className={`${td} text-right font-semibold`}>
                      {formatNumber(r.recommended_quantity)} <span className="font-normal text-stone-500">{r.product.unit}</span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </Table>
          )}
          <Link to="/rekomendasi" className="mt-2 inline-block text-sm font-medium text-teal-800 hover:underline">
            Lihat semua rekomendasi
          </Link>
        </section>
      </div>
    </>
  )
}
