<?php

use App\Models\Article;
use App\Support\CategoryFieldSchema;
use App\Support\QuillClassSanitizer;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

new class extends Component
{
    #[Locked]
    public Article $article;

    public function mount(Article $article): void
    {
        // Draft/archived cuma boleh dilihat admin (preview). Selain itu 404,
        // bukan 403, supaya orang luar nggak bisa tahu artikel itu ada.
        $canPreview = (bool) auth()->user()?->is_admin;
        abort_unless($article->status === 'published' || $canPreview, 404);

        $article->loadMissing('category', 'author');
        $this->article = $article;
    }

    /**
     * Hanya izinkan URL http/https (dan path relatif kalau diminta). Menolak
     * javascript:, data:, vbscript:, dst yang bisa dipakai buat XSS lewat href/src.
     */
    private function safeUrl(?string $url, bool $allowRelative = false): ?string
    {
        if (blank($url)) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (in_array($scheme, ['http', 'https'], true)) {
            return $url;
        }

        if ($allowRelative && $scheme === '' && str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        return null;
    }

    /**
     * Bersihkan HTML isi artikel (allowlist): script, iframe, onclick=, style=,
     * javascript: dll otomatis dibuang. Yang lolos cuma tag pemformatan biasa
     * (termasuk tabel), dan atribut class hanya yang dibuat editor (lihat QuillClassSanitizer).
     */
    private function sanitize(string $html): string
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowElement('a', ['href', 'title', 'target'])
            ->allowElement('img', ['src', 'alt', 'title'])
            // class tidak termasuk atribut "aman" bawaan. Izinkan hanya di elemen yang dipakai editor,
            // lalu nilainya disaring daftar putih QuillClassSanitizer.
            ->allowAttribute('class', ['p', 'h2', 'h3', 'h4', 'span', 'li', 'ul', 'ol', 'blockquote', 'strong', 'em', 'u', 's', 'sub', 'sup', 'code', 'pre', 'td', 'th', 'a'])
            // style hanya untuk elemen teks (warna teks/sorotan dari editor ditempel di span, atau di strong/em/dst kalau teksnya
            // juga tebal/miring); nilainya disaring ketat oleh QuillClassSanitizer (hanya color dan background-color).
            ->allowAttribute('style', ['span', 'strong', 'em', 'u', 's', 'sub', 'sup', 'code', 'a'])
            ->withAttributeSanitizer(new QuillClassSanitizer())
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowMediaSchemes(['https', 'http'])
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->forceAttribute('a', 'rel', 'noopener noreferrer');

        return (new HtmlSanitizer($config))->sanitize($html);
    }

    public function with(): array
    {
        $article = $this->article;

        // Isian khusus kategori: nama & jenis field dari definisi kategori, nilainya dari articles.field_values.
        // present() sudah membuang link/file yang tidak aman; teksnya tetap di-escape saat dirender.
        $items = CategoryFieldSchema::present(
            CategoryFieldSchema::for($article->category),
            CategoryFieldSchema::values($article->getAttributes()['field_values'] ?? null),
        );

        $isAction = fn (array $i) => in_array($i['type'], ['url', 'file'], true);

        return [
            'contentHtml' => $this->sanitize($article->content),
            'thumbnailUrl' => $this->safeUrl($article->thumbnail, allowRelative: true),
            // Field biasa tampil sebagai daftar info; field link dan file tampil sebagai tombol.
            'infoFields' => array_values(array_filter($items, fn ($i) => ! $isAction($i))),
            'actions' => array_values(array_filter($items, $isAction)),
            'related' => Article::query()
                ->where('category_id', $article->category_id)
                ->where('status', 'published')
                ->whereKeyNot($article->id)
                ->latest('published_at')
                ->limit(3)
                ->get(),
        ];
    }

    public function render()
    {
        return $this->view([])->title($this->article->title . ' - Nautivance');
    }
};
?>

<div>
    {{-- Breadcrumb --}}
    <div class="bg-slate-100 py-8 mb-10">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 text-sm text-slate-500">
            <a href="{{ route('home') }}" class="text-blue-600 hover:underline">Home</a>
            <span class="mx-1">&rsaquo;</span>
            <a href="{{ route('category.show', $article->category->slug) }}" class="text-blue-600 hover:underline">{{ $article->category->name }}</a>
        </div>
    </div>

    <article class="max-w-3xl mx-auto px-4 sm:px-6 pb-16">
        <small class="uppercase tracking-[0.18em] text-xs font-extrabold text-amber-500">{{ $article->category->name }}</small>
        <h1 class="font-serif text-3xl md:text-4xl font-bold text-[#10243a] mt-2 mb-4 leading-tight">{{ $article->title }}</h1>

        <div class="text-sm text-slate-500 mb-6">
            @if($article->published_at)
                <span>{{ $article->published_at->format('d M Y') }}</span>
            @endif
            @if($article->author)
                <span class="mx-1">&bull;</span>
                <span>{{ $article->author->name }}</span>
            @endif
            @if($article->status !== 'published')
                <span class="ml-2 rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-700">Preview ({{ $article->status }})</span>
            @endif
        </div>

        @if($thumbnailUrl)
            <img src="{{ $thumbnailUrl }}" alt="{{ $article->title }}" class="w-full h-64 md:h-80 object-cover rounded-2xl mb-8">
        @endif

        {{-- Info khusus kategori (field tambahan yang diatur admin di halaman Kategori) --}}
        @if($infoFields !== [] || $actions !== [])
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-5 mb-8">
                @if($infoFields !== [])
                    <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                        @foreach($infoFields as $field)
                            <div @class(['sm:col-span-2' => $field['wide']])>
                                <dt class="text-slate-500">{{ $field['label'] }}</dt>
                                <dd @class(['text-[#10243a]', 'font-semibold' => ! $field['wide'], 'whitespace-pre-line' => $field['wide']])>{{ $field['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif

                @if($actions !== [])
                    <div @class(['flex flex-wrap gap-3', 'mt-5' => $infoFields !== []])>
                        @foreach($actions as $action)
                            @if($action['type'] === 'url')
                                <a href="{{ $action['url'] }}" target="_blank" rel="noopener noreferrer nofollow"
                                   class="inline-block rounded-lg bg-[#d7a72b] px-5 py-3 text-sm font-extrabold text-[#10243a] hover:brightness-95 transition">
                                    {{ $action['label'] }} &rarr;
                                </a>
                            @else
                                <a href="{{ $action['url'] }}" download
                                   class="inline-block rounded-lg bg-[#0a3768] px-5 py-3 text-sm font-bold text-white hover:bg-[#06254a] transition">
                                    {{ $action['label'] }}@if($action['value'] !== '') ({{ $action['value'] }})@endif
                                </a>
                            @endif
                        @endforeach
                    </div>
                @endif
            </div>
        @endif

        {{-- Kotak beli file premium (tidak tampil kalau artikel gratis) --}}
        <livewire:buy-file :article-id="$article->id" />

        {{-- Isi artikel: sudah lewat sanitizer di with(), baru aman dirender unescaped --}}
        <div class="text-[17px] leading-relaxed text-[#10243a] break-words
            [&_p]:mb-5 [&_h2]:font-serif [&_h2]:text-2xl [&_h2]:font-bold [&_h2]:mt-8 [&_h2]:mb-3
            [&_h3]:font-serif [&_h3]:text-xl [&_h3]:font-bold [&_h3]:mt-6 [&_h3]:mb-2
            [&_h4]:font-serif [&_h4]:text-lg [&_h4]:font-bold [&_h4]:mt-5 [&_h4]:mb-2
            [&_strong]:text-[#0a3768] [&_em]:text-slate-600
            [&_a]:text-[#1474bd] [&_a]:underline
            [&_ul]:list-disc [&_ul]:pl-6 [&_ul]:mb-5 [&_ol]:list-decimal [&_ol]:pl-6 [&_ol]:mb-5 [&_li]:mb-1 [&_li_ul]:mb-0 [&_li_ol]:mb-0
            [&_img]:rounded-xl [&_img]:my-6 [&_img]:max-w-full [&_img]:h-auto
            [&_blockquote]:border-l-4 [&_blockquote]:border-[#d7a72b] [&_blockquote]:pl-4 [&_blockquote]:italic [&_blockquote]:text-slate-600 [&_blockquote]:my-6
            [&_pre]:my-5 [&_pre]:overflow-x-auto [&_pre]:rounded-lg [&_pre]:bg-slate-900 [&_pre]:p-4 [&_pre]:font-mono [&_pre]:text-sm [&_pre]:leading-relaxed [&_pre]:text-slate-100 [&_pre]:whitespace-pre
            [&_:not(pre)>code]:rounded [&_:not(pre)>code]:bg-slate-100 [&_:not(pre)>code]:px-1.5 [&_:not(pre)>code]:py-0.5 [&_:not(pre)>code]:font-mono [&_:not(pre)>code]:text-[0.9em] [&_:not(pre)>code]:text-[#0a3768]
            [&_table]:my-6 [&_table]:w-full [&_table]:border-collapse [&_table]:text-[0.95em]
            [&_td]:border [&_td]:border-slate-300 [&_td]:px-3 [&_td]:py-2 [&_td]:align-top
            [&_th]:border [&_th]:border-slate-300 [&_th]:bg-slate-100 [&_th]:px-3 [&_th]:py-2 [&_th]:text-left [&_th]:align-top
            [&_td_p]:mb-0 [&_th_p]:mb-0
            [&_.ql-align-center]:text-center [&_.ql-align-right]:text-right [&_.ql-align-justify]:text-justify
            [&_.ql-indent-1]:pl-[3em] [&_.ql-indent-2]:pl-[6em] [&_.ql-indent-3]:pl-[9em] [&_.ql-indent-4]:pl-[12em]
            [&_.ql-indent-5]:pl-[15em] [&_.ql-indent-6]:pl-[18em] [&_.ql-indent-7]:pl-[21em] [&_.ql-indent-8]:pl-[24em]
            [&_.ql-size-small]:text-[0.75em] [&_.ql-size-large]:text-[1.5em] [&_.ql-size-huge]:text-[2.5em]
            [&_.doc-link]:inline-block [&_.doc-link]:bg-slate-100 [&_.doc-link]:text-[#0a3768] [&_.doc-link]:no-underline [&_.doc-link]:font-bold [&_.doc-link]:px-4 [&_.doc-link]:py-2 [&_.doc-link]:rounded-lg">
            {!! $contentHtml !!}
        </div>
    </article>

    {{-- Artikel terkait --}}
    @if($related->isNotEmpty())
        <section class="bg-slate-50 py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6">
                <h2 class="font-serif text-2xl font-bold text-[#10243a] mb-5">Artikel Terkait</h2>
                <div class="space-y-4">
                    @foreach($related as $item)
                        <a href="{{ route('article.show', $item->slug) }}" wire:navigate class="block rounded-xl bg-white border border-slate-200 p-4 hover:shadow-md transition">
                            <h3 class="font-bold text-[#10243a] leading-snug">{{ $item->title }}</h3>
                            <p class="text-sm text-slate-500 mt-1">{{ $item->excerpt }}</p>
                        </a>
                    @endforeach
                </div>
            </div>
        </section>
    @endif
</div>