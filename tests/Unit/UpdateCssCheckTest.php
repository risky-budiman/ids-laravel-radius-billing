<?php

namespace Tests\Unit;

use App\Http\Controllers\SystemUpdateController;
use PHPUnit\Framework\TestCase;

/** Pembaruan dari web menolak update yang memakai kelas Tailwind baru yang belum ada di CSS hasil build. */
class UpdateCssCheckTest extends TestCase
{
    private const CSS = '.bg-rose-500{} .text-white{} .dark\:bg-sky-500\/10{} .mt-0\.5{} .btn-primary{}';

    public function test_reports_only_new_tailwind_utilities(): void
    {
        $diff = implode("\n", [
            '+++ b/resources/views/users/index.blade.php',
            '+    <span class="h-2 bg-rose-500 bg-teal-500 {{ $x }} mt-0.5">x</span>',
            "+        'finance' => ['bg-teal-500', 'dark:bg-sky-500/10 dark:text-cyan-300'],",
            "+    <x-icon name=\"check-circle\" /> {{ route('users.two-factor.reset') }} 'shield-check'",
            '-    <span class="bg-lime-900">dihapus, tidak dihitung</span>',
            ' <span class="bg-orange-900">konteks, tidak dihitung</span>',
        ]);

        $missing = SystemUpdateController::classesMissingFromCss($diff, self::CSS);

        sort($missing);
        $this->assertSame(['bg-teal-500', 'dark:text-cyan-300', 'h-2'], $missing);
    }

    public function test_no_built_css_means_no_check(): void
    {
        $this->assertSame([], SystemUpdateController::classesMissingFromCss('+<b class="bg-teal-500">', ''));
    }
}
