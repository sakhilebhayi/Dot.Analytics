@php $registry = app(\App\Services\Connect\SourceDirectory::class)->available(Auth::user()?->currentTeam); @endphp
<x-app-layout title="Sources">
    <x-slot name="header">
        <h1>Where your figures come from.</h1>
        @if ($registry)
        <p class="lede">The Dot platforms that send this company's figures here, whether their figures are arriving, and whether each one answers. Sending figures is separate from having access to a platform: access is managed in InfoDot.</p>
        @else
        <p class="lede">The Dot platforms that can send this company's figures here, and which of them do. Connecting a platform as a data source is separate from having access to it: access is managed in InfoDot.</p>
        @endif
    </x-slot>

    <div class="ws-frame">
        @if ($registry)
        <div id="connected-platforms"><livewire:analytics.sources-panel /></div>
        @else
        <div id="connected-platforms"><livewire:analytics.ecosystem-map-panel /></div>
        @endif
    </div>
</x-app-layout>
