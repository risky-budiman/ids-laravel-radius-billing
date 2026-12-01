<?php

namespace App\Http\Controllers;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Pusat dokumentasi: merender docs/*.md menjadi halaman dengan menu berkelompok, daftar isi, pencarian
 * (judul & subjudul semua halaman) dan navigasi sebelum/berikutnya.
 */
class DocsController extends Controller
{
    /** Kelompok menu & urutannya. Halaman yang tidak terdaftar masuk "Lainnya". */
    private const GROUPS = [
        'Mulai' => ['introduction', 'dashboard'],
        'Pelanggan & Layanan' => ['customers', 'broadband', 'billing', 'ticketing'],
        'Keuangan' => ['accounting', 'reports'],
        'Operasional' => ['network', 'inventory', 'users', 'hr', 'settings'],
        'Teknis & Server' => ['troubleshooting', 'deploy', 'api-wizard-aktivasi-dismantle'],
    ];

    /** Judul menu ringkas (judul lengkap tetap dari heading # di file). */
    private const SHORT_TITLES = [
        'introduction' => 'Pendahuluan',
        'troubleshooting' => 'Troubleshooting',
        'api-wizard-aktivasi-dismantle' => 'API Wizard Aktivasi',
        'deploy' => 'Deploy & Server',
        'hr' => 'Kepegawaian',
    ];

    public function index(string $page = 'introduction')
    {
        abort_unless(preg_match('/^[a-z0-9-]+$/', $page), 404);
        $path = base_path("docs/{$page}.md");
        abort_unless(File::exists($path), 404);

        $pages = $this->pages();
        $current = $pages->firstWhere('slug', $page);

        $markdown = File::get($path);
        [$html, $toc, $lead] = $this->render($markdown);

        $index = $pages->search(fn ($p) => $p['slug'] === $page);
        $prev = $index > 0 ? $pages[$index - 1] : null;
        $next = $pages[$index + 1] ?? null;

        $words = str_word_count(strip_tags($html));

        return view('docs.index', [
            'page' => $page,
            'current' => $current,
            'html' => $html,
            'lead' => $lead,
            'toc' => $toc,
            'navigation' => $pages->groupBy('group'),
            'searchIndex' => $pages->map(fn ($p) => ['slug' => $p['slug'], 'title' => $p['title'], 'group' => $p['group'], 'headings' => $p['headings']])->values(),
            'prev' => $prev,
            'next' => $next,
            'readingMinutes' => max(1, (int) ceil($words / 200)),
            'updatedAt' => Carbon::createFromTimestamp(File::lastModified($path))->locale('id'),
        ]);
    }

    /** Semua halaman (urut sesuai kelompok) beserta judul, ringkasan & subjudul untuk pencarian. */
    private function pages()
    {
        $order = collect(self::GROUPS)->flatMap(fn ($slugs, $group) => collect($slugs)->mapWithKeys(fn ($s) => [$s => $group]));

        return collect(File::files(base_path('docs')))
            ->filter(fn ($f) => $f->getExtension() === 'md')
            ->map(function ($file) use ($order) {
                $slug = $file->getFilenameWithoutExtension();
                $text = File::get($file->getPathname());
                $title = preg_match('/^#\s+(.+)$/m', $text, $m) ? trim($m[1]) : Str::headline($slug);
                $headings = [];
                if (preg_match_all('/^(##|###)\s+(.+)$/m', $text, $hm, PREG_SET_ORDER)) {
                    foreach ($hm as $h) {
                        $label = trim(strip_tags(Str::inlineMarkdown(trim($h[2]))));
                        $headings[] = ['id' => Str::slug($label), 'text' => html_entity_decode($label)];
                    }
                }

                return [
                    'slug' => $slug,
                    'title' => $title,
                    'nav' => self::SHORT_TITLES[$slug] ?? $title,
                    'summary' => $this->summary($text),
                    'group' => $order[$slug] ?? 'Lainnya',
                    'headings' => $headings,
                    'sort' => $order->keys()->search($slug) === false ? 999 : $order->keys()->search($slug),
                ];
            })
            ->sortBy([['sort', 'asc'], ['title', 'asc']])
            ->values();
    }

    /**
     * Paragraf pengantar (sebelum subjudul ## pertama; bukan kutipan/daftar/tabel) sebagai deskripsi halaman.
     * Halaman tanpa pengantar tidak diberi deskripsi.
     */
    private function summary(string $markdown): ?string
    {
        $intro = preg_split('/^##\s/m', $markdown, 2)[0];
        foreach (preg_split('/\R{2,}/', $intro) as $block) {
            $block = trim($block);
            if ($block === '' || preg_match('/^(#|>|\||-|\*|\d+\.|```)/', $block)) {
                continue;
            }
            $text = html_entity_decode(strip_tags(Str::inlineMarkdown(preg_replace('/\s+/', ' ', $block))), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return Str::limit(trim($text), 220);
        }

        return null;
    }

    /**
     * Markdown → HTML: judul # dilepas (ditampilkan di kepala halaman), h2/h3 diberi id & tautan jangkar,
     * tabel dibungkus agar bisa digeser di layar kecil, tautan luar dibuka di tab baru. Paragraf pengantar
     * (paragraf pertama sebelum subjudul ##) dipisah sebagai lead supaya tidak tampil dua kali.
     *
     * @return array{0: string, 1: list<array{id: string, text: string, level: int}>, 2: ?string}
     */
    private function render(string $markdown): array
    {
        $markdown = preg_replace('/^#\s+.+\R/m', '', $markdown, 1);
        $raw = Str::markdown($markdown);

        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div id="docs-root">' . $raw . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);

        $root = $xpath->query('//div[@id="docs-root"]')->item(0);

        $lead = null;
        foreach (iterator_to_array($root->childNodes) as $node) {
            if (! $node instanceof \DOMElement) {
                continue;
            }
            if ($node->nodeName === 'h2') {
                break;
            }
            if ($node->nodeName === 'p') {
                $lead = '';
                foreach ($node->childNodes as $c) {
                    $lead .= $dom->saveHTML($c);
                }
                $root->removeChild($node);
                break;
            }
        }

        $toc = [];
        $used = [];
        foreach ($xpath->query('//h2|//h3') as $h) {
            $text = trim($h->textContent);
            $id = Str::slug($text) ?: 'bagian';
            $base = $id;
            for ($i = 2; isset($used[$id]); $i++) {
                $id = "{$base}-{$i}";
            }
            $used[$id] = true;
            $h->setAttribute('id', $id);

            $a = $dom->createElement('a', '#');
            $a->setAttribute('href', "#{$id}");
            $a->setAttribute('class', 'docs-anchor');
            $a->setAttribute('aria-label', "Tautan ke bagian {$text}");
            $h->appendChild($a);

            $toc[] = ['id' => $id, 'text' => $text, 'level' => $h->nodeName === 'h2' ? 2 : 3];
        }

        foreach (iterator_to_array($xpath->query('//table')) as $table) {
            $wrap = $dom->createElement('div');
            $wrap->setAttribute('class', 'docs-table');
            $table->parentNode->replaceChild($wrap, $table);
            $wrap->appendChild($table);
        }

        foreach ($xpath->query('//a[starts-with(@href, "http")]') as $a) {
            $a->setAttribute('target', '_blank');
            $a->setAttribute('rel', 'noopener');
        }

        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= $dom->saveHTML($child);
        }

        return [$html, $toc, $lead];
    }
}
