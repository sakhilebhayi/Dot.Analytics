@php
    $infodot = rtrim((string) config('ecosystem.platforms.infodot.url', 'https://infodot.co.za'), '/');
    $figures = [
        'reporting' => 'Figures arriving',
        'late' => 'Figures late',
        'waiting' => 'Waiting for its first figures',
        'stopped' => 'Stopped by your company',
        'none' => 'Sends no daily figures yet',
    ];
    $reach = [
        'answering' => 'Answers when asked',
        'not_answering' => 'Did not answer',
        'not_offered' => 'Cannot be asked yet',
        'nothing_held' => 'Holds nothing for this company',
        'sharing_stopped' => 'Sharing stopped by your company in InfoDot',
    ];
@endphp
<section class="bp src" data-testid="sources" aria-labelledby="src-title">
    <div class="bp-head">
        <h2 id="src-title">Sources</h2>
        <p>The platforms that send figures for {{ Auth::user()?->currentTeam?->name ?? 'your company' }} here. The list comes from InfoDot, so there is nothing to connect by hand. Which platforms the company may use is managed <a href="{{ $infodot }}/platforms">in InfoDot</a>, and what they share with each other on <a href="{{ $infodot }}/connected-platforms">Connected platforms</a>.</p>
    </div>

    @if($loading)
        <p class="bp-note" data-testid="sources-loading">Asking each platform whether it answers.</p>
    @else
        @php $directory = $this->directory; @endphp

        @if($directory['sources'] === [])
            <p class="bp-note" data-testid="sources-empty">No platform sends this company's figures yet. A platform appears here once InfoDot connects it and it holds something for the company.</p>
        @else
            <div class="bp-group src-list">
                <ul>
                    @foreach($directory['sources'] as $source)
                        <li class="src-row" data-source="{{ $source['key'] }}" data-figures="{{ $source['figures'] }}" @if($source['reach']) data-reach="{{ $source['reach'] }}" @endif>
                            <div class="src-what">
                                <span class="bp-name">{{ $source['name'] }}</span>
                                <span class="bp-state src-figures">{{ $figures[$source['figures']].($source['last_received_at'] ? ', last received '.$source['last_received_at']->diffForHumans() : '') }}</span>
                            </div>
                            <div class="src-detail">
                                @if($source['figures_for'])<span>Newest figures are for {{ $source['figures_for']->format('j M Y') }}</span>@endif
                                @if($source['reach'])<span class="src-reach">{{ $reach[$source['reach']].($source['last_change_at'] ? ', last change there '.$source['last_change_at']->diffForHumans() : '') }}</span>@endif
                            </div>
                            @if($source['sends_figures'])
                                @can('manage-platforms')
                                    @if($source['figures'] === 'stopped')
                                        <button type="button" class="src-act" wire:click="resume('{{ $source['key'] }}')">Receive figures again</button>
                                    @else
                                        <button type="button" class="src-act" wire:click="stop('{{ $source['key'] }}')" wire:confirm="Stop receiving figures from {{ $source['name'] }}? Figures already received are kept.">Stop receiving</button>
                                    @endif
                                @endcan
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="btns">
            <button type="button" class="src-check" wire:click="checkNow" wire:loading.attr="disabled" wire:target="checkNow">
                <span wire:loading.remove wire:target="checkNow">Check now</span>
                <span wire:loading wire:target="checkNow">Checking</span>
            </button>
            @if($note)<span class="bp-state" role="status">{{ $note }}</span>@endif
        </div>
        <p class="bp-source">Source: InfoDot's registry and the figures held here.@if($directory['checked_at']) Platforms last asked {{ $directory['checked_at']->diffForHumans() }}.@endif Figures arrive once a day; asking a platform stores nothing.</p>
    @endif
</section>
