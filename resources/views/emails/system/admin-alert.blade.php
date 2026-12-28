<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
</head>
<body style="padding: 16px; font-family: Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1f2937;">
    <h1 style="font-size: 20px;">{{ $title }}</h1>
    @foreach ($lines as $line)
        <p>{{ $line }}</p>
    @endforeach
    <p><a href="{{ url('/admin') }}">Otevřít administraci</a></p>
</body>
</html>
