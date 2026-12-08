{{-- Everything here is escaped text: the answer comes from the LLM, the source lines from statement data. --}}
<x-filament-panels::page>
    <form wire:submit="ask" class="grid gap-y-4">
        {{ $this->form }}

        <div>
            {{-- Livewire disables a form's submit button while wire:submit runs; the target adds Filament's spinner. --}}
            <x-filament::button type="submit" wire:target="ask">
                {{ __('Ask') }}
            </x-filament::button>
        </div>
    </form>

    @if ($answer)
        <x-filament::section :heading="__('Answer')">
            <p style="white-space: pre-line">{{ $answer['text'] }}</p>

            @unless ($answer['has_source'])
                <div style="margin-top: 0.75rem">
                    <x-filament::badge color="warning" icon="heroicon-o-exclamation-triangle">
                        {{ __('Answer without a source') }}
                    </x-filament::badge>
                </div>
            @endunless

            @if ($answer['unverified_amounts'])
                <div style="margin-top: 0.75rem">
                    <x-filament::badge color="danger" icon="heroicon-o-exclamation-triangle">
                        {{ __('Amount does not match the source:') }} {{ implode(', ', $answer['unverified_amounts']) }}
                    </x-filament::badge>
                </div>
            @endif
        </x-filament::section>

        @if ($answer['sources'])
            <x-filament::section :heading="__('Sources')">
                @foreach ($answer['sources'] as $source)
                    <div style="margin-bottom: 0.75rem">
                        <p>
                            <strong>{{ $source['label'] }}</strong>
                            <code>{{ $source['tool'] }}</code>
                            @if ($source['arguments'] !== '')
                                <span>({{ $source['arguments'] }})</span>
                            @endif
                        </p>
                        <ul style="list-style: disc; padding-left: 1.25rem">
                            @foreach ($source['lines'] as $line)
                                <li>{{ $line }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach

                @if ($answer['links'])
                    <p>
                        {{ __('Cited transactions:') }}
                        @foreach ($answer['links'] as $link)
                            <x-filament::link :href="$link['url']">#{{ $link['id'] }}</x-filament::link>@if (! $loop->last), @endif
                        @endforeach
                    </p>
                @endif
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
