<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <title>Chyba systému</title>
</head>
<body style="padding: 16px; font-family: Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1f2937;">
    <h1 style="font-size: 20px; color: #b91c1c;">V rezervačním systému nastala chyba</h1>
    <p>
        Kde: <strong>{{ $source }}</strong><br>
        Typ: {{ $errorClass }}<br>
        Místo v kódu: {{ $location }}<br>
        Čas: {{ now()->format('j. n. Y H:i:s') }}
    </p>
    <p>{{ $action ?? 'Podrobnosti najdete v logu aplikace (storage/logs).' }}</p>
    <p style="font-size: 13px; color: #4b5563;">Stejnou chybu hlásíme nejvýš jednou za 30 minut.</p>
</body>
</html>
