<?php

namespace Tests\Feature;

use App\Support\VersionBumpRule;
use Tests\TestCase;

/** Jenis kenaikan versi dari pesan commit (hook post-commit → app:bump-version auto). */
class VersionBumpRuleTest extends TestCase
{
    public function test_type_follows_conventional_commit(): void
    {
        $cases = [
            'feat(billing): optional late fees' => 'minor',
            'feat: new page' => 'minor',
            'fix(genieacs): sync timeouts' => 'patch',
            'docs(deploy): upgrade guide' => 'patch',
            'style(users): professional forms' => 'patch',
            'refactor: cleanup' => 'patch',
            'Perbaikan tampilan invoice' => 'patch',
            'feat(api)!: remove v0 endpoints' => 'major',
            "fix: rename field\n\nBREAKING CHANGE: field `foo` diganti `bar`" => 'major',
            'fix: tweak #minor' => 'minor',
            'feat: small toggle #patch' => 'patch',
            'chore: new numbering #major' => 'major',
            // Tag di isi pesan hanyalah penjelasan, bukan perintah
            "fix(changelog): bump by type\n\nfeat!/BREAKING CHANGE/#major -> major, #minor/#patch override" => 'patch',
        ];
        foreach ($cases as $message => $expected) {
            $this->assertSame($expected, VersionBumpRule::fromMessage($message), $message);
        }
    }

    public function test_bump_command_accepts_explicit_types(): void
    {
        $file = base_path('VERSION');
        $original = file_get_contents($file);
        try {
            file_put_contents($file, '1.5.191');
            $this->artisan('app:bump-version', ['type' => 'minor'])->assertSuccessful();
            $this->assertSame('1.6.0', file_get_contents($file));
            $this->artisan('app:bump-version', ['type' => 'patch'])->assertSuccessful();
            $this->assertSame('1.6.1', file_get_contents($file));
            $this->artisan('app:bump-version', ['type' => 'major'])->assertSuccessful();
            $this->assertSame('2.0.0', file_get_contents($file));
        } finally {
            file_put_contents($file, $original);
        }
    }
}
