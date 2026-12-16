<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Recuperar contraseña | La Mansión</title></head>
<body>
<main style="max-width:440px;margin:60px auto;font-family:system-ui;padding:20px">
<h1>Restablecer contraseña</h1>
@if ($errors->any())
<div role="alert">{{ $errors->first() }}</div>
@endif
<form method="POST" action="{{ route('huesped.password.update') }}">
@csrf
<input type="hidden" name="token" value="{{ $token }}">
<p><label>Correo electrónico<br><input type="email" name="email" value="{{ old('email', $email) }}" required autocomplete="email"></label></p>
<p><label>Nueva contraseña<br><input type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password"></label></p>
<p><label>Confirmar contraseña<br><input type="password" name="password_confirmation" required minlength="8" maxlength="72" autocomplete="new-password"></label></p>
<button type="submit">Restablecer contraseña</button>
</form>
</main>
</body></html>
