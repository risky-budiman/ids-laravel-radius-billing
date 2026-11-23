<?php

namespace App\Support;

/**
 * Jenis kenaikan versi dari pesan commit (semantic versioning):
 *  - major : `#major`, `BREAKING CHANGE`, atau tanda seru setelah jenis (`feat!:` / `fix(api)!:`)
 *  - minor : `#minor`, atau commit fitur (`feat: …`)
 *  - patch : `#patch`, atau jenis lain (`fix`, `docs`, `style`, `refactor`, `chore`, pesan bebas)
 * Tag eksplisit (#major/#minor/#patch) di baris judul selalu menang. Tag dibuang dari teks changelog (ChangelogBuilder).
 */
class VersionBumpRule
{
    public static function fromMessage(string $message): string
    {
        // Tag hanya dibaca dari baris judul: isi pesan boleh menyebut "#major" sebagai penjelasan
        $subject = trim(strtok($message, "\n") ?: '');
        if (preg_match('/#(major|minor|patch)\b/i', $subject, $m)) {
            return strtolower($m[1]);
        }

        if (preg_match('/^\w+(\([^)]*\))?!:/', $subject) || preg_match('/^BREAKING[ -]CHANGE:/m', $message)) {
            return 'major';
        }

        return preg_match('/^feat(\([^)]*\))?:/i', $subject) ? 'minor' : 'patch';
    }
}
