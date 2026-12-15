@extends('layouts.public')
@section('title', 'Daftar · BananaSense')
@section('content')
<div class="auth-shell">
    <div class="auth-columns">
        <div class="auth-art"><img src="{{ asset('images/auth-side.png') }}" alt="Ilustrasi penyimpanan pisang BananaSense" loading="lazy"></div>
        <div class="auth-form-panel">
            <section class="auth-card">
                <span class="kicker">Buat akun</span>
                <h1>Buat akun BananaSense</h1>
                <p>Daftar untuk mengakses dashboard monitoring.</p>
                @if($errors->any())<div class="alert red" role="alert"><b>Periksa isian:</b> {{ $errors->first() }}</div>@endif
                <form class="stack auth-form" method="post" action="{{ route('register.store') }}">
                    @csrf
                    <label>Nama<input class="input" name="name" type="text" value="{{ old('name') }}" autocomplete="name" required autofocus></label>
                    <label>Email<input class="input" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required></label>
                    <label>Kata sandi<input class="input" name="password" type="password" autocomplete="new-password" required></label>
                    <label>Konfirmasi kata sandi<input class="input" name="password_confirmation" type="password" autocomplete="new-password" required></label>
                    <button class="button primary" type="submit">Daftar</button>
                </form>
                <p class="auth-footer">Sudah punya akun? <a href="{{ route('login') }}">Masuk</a></p>
            </section>
        </div>
    </div>
</div>
@endsection
