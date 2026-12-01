<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan dasar untuk semua respons:
 *  - X-Frame-Options SAMEORIGIN: halaman aplikasi tidak bisa disisipkan diam-diam di situs lain (clickjacking);
 *    iframe pembayaran Midtrans/Xendit di halaman kita tetap jalan karena yang dibatasi hanya halaman kita sendiri.
 *  - X-Content-Type-Options nosniff, Referrer-Policy, Permissions-Policy (kamera & lokasi hanya untuk situs ini —
 *    dipakai absensi), dan HSTS bila diakses lewat HTTPS.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Frame-Options', 'SAMEORIGIN', false);
        $headers->set('X-Content-Type-Options', 'nosniff', false);
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
        $headers->set('Permissions-Policy', 'camera=(self), geolocation=(self), microphone=()', false);
        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000', false);
        }

        return $response;
    }
}
