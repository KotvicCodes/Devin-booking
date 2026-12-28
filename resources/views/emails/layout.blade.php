@php($settings = app(\App\Settings\GeneralSettings::class))
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title }}</title>
</head>
<body style="margin: 0; padding: 16px; background-color: #f3f4f6; font-family: Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #1f2937;">
    <div style="max-width: 600px; margin: 0 auto; padding: 24px; background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 8px;">
        <h1 style="margin: 0 0 16px; font-size: 20px; line-height: 1.3; color: #111827;">@yield('heading')</h1>

        @yield('content')

        <p style="margin: 24px 0 0;">S pozdravem<br>tým správy chaty Děvín</p>

        @if ($settings->contact_email !== '' || $settings->contact_phone !== '')
            <p style="margin: 16px 0 0; padding-top: 16px; border-top: 1px solid #e5e7eb; font-size: 13px; color: #4b5563;">
                Potřebujete něco změnit nebo se zeptat?
                @if ($settings->contact_email !== '')
                    Napište na <a href="mailto:{{ $settings->contact_email }}" style="color: #1a56db;">{{ $settings->contact_email }}</a>{{ $settings->contact_phone !== '' ? '' : '.' }}
                @endif
                @if ($settings->contact_phone !== '')
                    {{ $settings->contact_email !== '' ? 'nebo zavolejte' : 'Zavolejte' }} na {{ $settings->contact_phone }}.
                @endif
            </p>
        @endif
    </div>
</body>
</html>
