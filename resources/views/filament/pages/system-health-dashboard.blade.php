<x-filament-panels::page>
    @if ($problems === [])
        <x-filament::callout color="success" icon="heroicon-o-check-circle" heading="Vše je v pořádku" />
    @else
        <x-filament::callout color="danger" icon="heroicon-o-exclamation-triangle" heading="Potřebuje pozornost">
            <x-slot name="description">
                @foreach ($problems as $problem)
                    <p>{{ $problem }}</p>
                @endforeach
            </x-slot>
        </x-filament::callout>
    @endif

    <x-filament::section heading="Provoz">
        <dl style="display: grid; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); gap: 1.25rem;">
            @foreach ($facts as $label => $value)
                <div>
                    <dt style="font-size: 0.875rem; opacity: 0.75;">{{ $label }}</dt>
                    <dd style="font-weight: 600;">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section heading="Poslední chyby v logu" description="Úplné záznamy jsou na serveru ve složce storage/logs.">
        @forelse ($errors as $error)
            <p style="font-size: 0.875rem; overflow-wrap: anywhere;">{{ $error['time'] }}: {{ $error['type'] }}</p>
        @empty
            <p style="font-size: 0.875rem;">Žádné chyby.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
