@php
    $status = isset($exception) && method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 400;
    $messages = [
        401 => 'Anda perlu masuk terlebih dahulu.',
        413 => 'File atau data yang dikirim terlalu besar. Perkecil ukurannya lalu coba lagi.',
        422 => 'Data yang dikirim tidak bisa diproses. Periksa kembali isian Anda.',
    ];
@endphp
@extends('errors.layout')
@section('code', (string) $status)
@section('title', 'Permintaan tidak bisa diproses')
@section('message', $messages[$status] ?? 'Permintaan ini tidak bisa diproses. Kembali ke halaman sebelumnya lalu coba lagi.')
@section('icon', 'M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z')
