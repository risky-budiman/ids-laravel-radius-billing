@php $status = isset($exception) && method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 500; @endphp
@extends('errors.layout')
@section('code', (string) $status)
@section('title', 'Layanan sedang bermasalah')
@section('message', 'Server sedang mengalami gangguan sementara. Coba lagi beberapa saat lagi; bila berlanjut, hubungi administrator.')
@section('icon', 'M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z')
