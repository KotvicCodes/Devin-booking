@props(['title', 'heading'])
<!DOCTYPE html>
<html lang="cs">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
    <title>{{ $title }}</title>
    <link rel="icon" href="/favicon.ico">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>

<body class="bg-neutral-secondary-medium dark:bg-gray-900 py-10 font-sans antialiased text-body dark:text-gray-400">
    <header class="max-w-4xl mx-auto mb-8 text-center px-4">
        <h1 class="text-3xl font-bold text-heading dark:text-white tracking-tight">{{ $heading }}</h1>
        <p class="mt-2 text-sm">Chata Děvín</p>
    </header>

    <main class="max-w-4xl mx-auto px-4 space-y-8">
        {{ $slot }}
    </main>
</body>

</html>
