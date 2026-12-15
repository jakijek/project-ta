@extends('layouts.public')
@section('title', 'Masuk · BananaSense')
@section('content')
<div class="auth-shell">
    <div class="auth-columns">
        <div class="auth-art"><img src="{{ asset('images/auth-side.png') }}" alt="Ilustrasi penyimpanan pisang BananaSense" loading="lazy"></div>
        <div class="auth-form-panel">
            <section class="auth-card">
                <span class="kicker">Akses sistem</span>
                <h1>Masuk</h1>
                <p>Akses dashboard monitoring BananaSense.</p>
                @if($errors->any())<div class="alert red" role="alert"><b>Kredensial tidak sesuai.</b> Periksa kembali data yang dimasukkan.</div>@endif
                <form class="stack auth-form" method="post" action="{{ route('login.store') }}">
                    @csrf
                    <label>Email<input class="input" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required autofocus></label>
                    <label>Kata sandi<input class="input" name="password" type="password" autocomplete="current-password" required></label>
                    <label class="remember"><input name="remember" type="checkbox" value="1"> Ingat saya</label>
                    <button class="button primary" type="submit">Masuk</button>
                </form>
                @if(config('auth.registration_enabled'))<p class="auth-footer">Belum memiliki akun? <a href="{{ route('register') }}">Daftar</a></p>@endif
            </section>
        </div>
    </div>
</div>
@endsection
