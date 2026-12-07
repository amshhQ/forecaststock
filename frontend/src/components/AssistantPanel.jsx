import { useMutation, useQuery } from '@tanstack/react-query'
import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router'
import { api } from '../api/client'
import { Icon } from './icons'

const QUICK_QUESTIONS = ['Barang apa yang perlu dibeli?', 'Stok apa yang hampir habis?', 'Prediksi minggu ini', 'Cara catat penjualan']

function checkLines(checks) {
  if (checks.length === 0) return ['Halo, saya asisten ForecastStock. Hari ini tidak ada data yang perlu dicek.']
  return [`Halo, saya asisten ForecastStock. Ada ${checks.length} hal yang perlu diperhatikan:`, ...checks.map((c) => `- ${c.message}`)]
}

function Message({ message, onChoose, onNavigate }) {
  if (message.from === 'user') {
    return <p className="ml-8 self-end rounded-2xl rounded-br-sm bg-teal-700 px-3 py-2 text-sm text-white">{message.text}</p>
  }
  return (
    <div className="mr-6 space-y-2 self-start rounded-2xl rounded-bl-sm bg-stone-100 px-3 py-2 text-sm text-stone-800">
      {message.lines.map((line, i) =>
        line.startsWith('- ') ? (
          <p key={i} className="pl-3 -indent-3">
            {'• '}
            {line.slice(2)}
          </p>
        ) : (
          <p key={i}>{line}</p>
        ),
      )}
      {message.choices?.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {message.choices.map((choice) => (
            <button
              key={choice.id}
              type="button"
              onClick={() => onChoose(message.question, choice)}
              className="rounded-full border border-teal-700 bg-white px-2.5 py-1 text-xs font-medium text-teal-800 hover:bg-teal-50"
            >
              {choice.name}
            </button>
          ))}
        </div>
      )}
      {message.link && (
        <Link to={message.link.to} onClick={onNavigate} className="inline-block text-xs font-semibold text-teal-800 underline hover:no-underline">
          {message.link.label}
        </Link>
      )}
    </div>
  )
}

export default function AssistantPanel() {
  const [open, setOpen] = useState(false)
  const [text, setText] = useState('')
  const [messages, setMessages] = useState([])
  const listRef = useRef(null)
  const inputRef = useRef(null)

  const checks = useQuery({ queryKey: ['assistant-checks'], queryFn: () => api('/assistant/checks'), enabled: open, staleTime: 0 })

  const chat = useMutation({
    mutationFn: (body) => api('/assistant/chat', { method: 'POST', body }),
    onSuccess: (data, body) => setMessages((list) => [...list, { from: 'assistant', ...data, question: body.message }]),
    onError: (error) => setMessages((list) => [...list, { from: 'assistant', lines: [error.message] }]),
  })

  useEffect(() => {
    if (open) inputRef.current?.focus()
  }, [open])

  useEffect(() => {
    listRef.current?.scrollTo({ top: listRef.current.scrollHeight })
  }, [messages, checks.data, chat.isPending])

  function send(message, choice) {
    const question = message.trim()
    if (!question || chat.isPending) return
    setMessages((list) => [...list, { from: 'user', text: choice ? choice.name : question }])
    chat.mutate(choice ? { message: question, product_id: choice.id } : { message: question })
    setText('')
  }

  if (!open) {
    return (
      <button
        type="button"
        onClick={() => setOpen(true)}
        className="fixed bottom-4 right-4 z-40 flex items-center gap-2 rounded-full bg-teal-700 px-4 py-3 text-sm font-semibold text-white shadow-lg hover:bg-teal-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2"
      >
        <Icon name="chat" className="h-5 w-5" />
        Tanya Asisten
      </button>
    )
  }

  return (
    <section
      aria-label="Asisten ForecastStock"
      className="fixed inset-x-4 bottom-4 z-40 flex h-[min(34rem,calc(100vh-2rem))] flex-col rounded-2xl border border-stone-200 bg-white shadow-xl sm:left-auto sm:w-96"
      onKeyDown={(e) => e.key === 'Escape' && setOpen(false)}
    >
      <header className="flex items-center justify-between border-b border-stone-200 px-4 py-3">
        <div>
          <h2 className="text-sm font-semibold text-stone-900">Asisten ForecastStock</h2>
          <p className="text-xs text-stone-500">Jawaban diambil dari data toko Anda</p>
        </div>
        <button type="button" aria-label="Tutup asisten" onClick={() => setOpen(false)} className="rounded-lg p-1.5 text-stone-500 hover:bg-stone-100">
          <Icon name="close" />
        </button>
      </header>

      <div ref={listRef} aria-live="polite" className="flex flex-1 flex-col gap-3 overflow-y-auto px-4 py-3">
        {checks.isPending && <p className="text-sm text-stone-500">Memeriksa data toko…</p>}
        {checks.isError && <Message message={{ lines: [checks.error.message] }} />}
        {checks.data && <Message message={{ lines: checkLines(checks.data) }} />}
        {messages.map((message, i) => (
          <Message key={i} message={message} onChoose={send} onNavigate={() => setOpen(false)} />
        ))}
        {chat.isPending && <p className="text-sm text-stone-500">Mencari jawaban…</p>}
      </div>

      <div className="flex gap-1.5 overflow-x-auto border-t border-stone-100 px-4 pt-2">
        {QUICK_QUESTIONS.map((q) => (
          <button
            key={q}
            type="button"
            onClick={() => send(q)}
            className="shrink-0 rounded-full border border-stone-300 px-2.5 py-1 text-xs text-stone-700 hover:bg-stone-50"
          >
            {q}
          </button>
        ))}
      </div>
      <form
        className="flex gap-2 px-4 py-3"
        onSubmit={(e) => {
          e.preventDefault()
          send(text)
        }}
      >
        <label htmlFor="pertanyaan-asisten" className="sr-only">
          Pertanyaan untuk asisten
        </label>
        <input
          ref={inputRef}
          id="pertanyaan-asisten"
          value={text}
          maxLength={300}
          onChange={(e) => setText(e.target.value)}
          placeholder="Contoh: stok gula tinggal berapa?"
          className="min-w-0 flex-1 rounded-lg border border-stone-300 px-3 py-2 text-sm focus:border-teal-600 focus:outline-none focus:ring-1 focus:ring-teal-600"
        />
        <button type="submit" disabled={chat.isPending || !text.trim()} className="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white hover:bg-teal-800 disabled:opacity-50">
          Kirim
        </button>
      </form>
    </section>
  )
}
