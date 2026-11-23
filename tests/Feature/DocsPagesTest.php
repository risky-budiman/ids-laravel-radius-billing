<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Semua halaman dokumentasi (docs/*.md) bisa dibuka dan memakai nama menu yang berlaku. */
class DocsPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_docs_page_renders(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => true]));
        $files = File::files(base_path('docs'));
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $slug = $file->getFilenameWithoutExtension();
            $this->get(route('docs.index', $slug))->assertOk();
            // Nama menu lama berbahasa Inggris yang sudah tidak ada di aplikasi
            $text = File::get($file->getPathname());
            foreach (['`Billing`', 'Support > Tickets', 'Accounting > Reports', 'Settings > Company Profile', 'Inventory > Items', 'Mark as Paid'] as $old) {
                $this->assertStringNotContainsString($old, $text, "{$slug}.md masih memakai '{$old}'");
            }
        }
        $this->get(route('docs.index', 'deploy'))->assertSee('Checklist Deploy');
    }

    public function test_page_has_grouped_nav_toc_anchors_and_prev_next(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => true]));

        $res = $this->get(route('docs.index', 'accounting'))->assertOk()
            // judul dari heading # file, menu berkelompok & judul ringkas
            ->assertSee('<title>Akuntansi &amp; Keuangan', false)
            ->assertSee('Keuangan')->assertSee('Pelanggan &amp; Layanan', false)->assertSee('API Wizard Aktivasi')
            // h2 diberi id + jangkar, tabel dibungkus, sebelum/berikutnya
            ->assertSee('id="bagan-akun-coa"', false)->assertSee('class="docs-anchor"', false)
            ->assertSee('class="docs-table"', false)
            ->assertSee('Sebelumnya')->assertSee('Berikutnya');

        $toc = collect($res->viewData('toc'));
        $this->assertSame('bagan-akun-coa', $toc->first()['id']);
        $this->assertTrue($toc->contains('level', 3));
        $this->assertSame('ticketing', $res->viewData('prev')['slug']);
        $this->assertSame('reports', $res->viewData('next')['slug']);
        // H1 tidak ganda di isi artikel
        $this->assertStringNotContainsString('<h1>', $res->viewData('html'));

        // Hasil pencarian memakai URL dari nama route (dulu /docs/… tanpa prefix /admin → 404)
        $tpl = route('docs.index', '__slug__');
        $res->assertSee((string) \Illuminate\Support\Js::from($tpl), false);
        foreach ($res->viewData('searchIndex') as $p) {
            $this->get(str_replace('__slug__', $p['slug'], $tpl))->assertOk();
        }

        $this->get(str_replace('__slug__', '..%2F.env', $tpl))->assertNotFound();
        $this->get(route('docs.index', 'tidak-ada'))->assertNotFound();
    }
}
