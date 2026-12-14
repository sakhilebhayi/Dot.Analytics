{{-- Dashboard presets (T6): a ruled list, one row per preset, saying in words what it can show now and what to connect. --}}
<section aria-labelledby="dashboard-presets-h" style="border:1px solid var(--line);background:var(--ink-soft);margin-bottom:1rem;">
    <div style="padding:0.75rem 1rem;background:var(--panel);border-bottom:1px solid var(--line);">
        <h3 id="dashboard-presets-h" class="font-display" style="font-size:0.85rem;font-weight:600;color:var(--paper);margin:0;">Start from a preset</h3>
        <p style="font-size:0.72rem;color:var(--mist);margin:0.25rem 0 0;max-width:62ch;">Ready-made dashboards for a role or a kind of business. A preset adds a widget only for a platform you have connected, and you can rearrange or remove anything after.</p>
        @error('preset') <p role="alert" style="color:var(--danger);font-size:0.72rem;margin:0.4rem 0 0;">{{ $message }}</p> @enderror
    </div>
    @foreach(collect($this->presets)->groupBy('group', preserveKeys: true) as $group => $presets)
        <p class="font-mono" style="font-size:0.6rem;letter-spacing:0.12em;text-transform:uppercase;color:var(--gold-soft);margin:0;padding:0.6rem 1rem 0.3rem;">{{ $group }}</p>
        <ul role="list" style="list-style:none;margin:0;padding:0;">
            @foreach($presets as $key => $preset)
                <li style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0.5rem 1rem;padding:0.7rem 1rem;border-top:1px solid var(--line);">
                    <div style="flex:1 1 22rem;min-width:0;">
                        <p style="font-size:0.8rem;font-weight:600;color:var(--paper);margin:0;">{{ $preset['name'] }}</p>
                        <p style="font-size:0.72rem;color:var(--mist);margin:0.15rem 0 0;">{{ $preset['for'] }}</p>
                        <p class="font-mono" style="font-size:0.64rem;color:var(--mist);margin:0.3rem 0 0;">
                            <span style="color:var(--paper);font-variant-numeric:tabular-nums;">{{ $preset['available'] }} of {{ $preset['total'] }}</span> widgets ready
                            @if($preset['missing'] !== [] && $preset['available'] > 0) · connect {{ implode(', ', $preset['missing']) }} for the rest @endif
                        </p>
                    </div>
                    @if($preset['available'] > 0)
                        <button type="button" wire:click="createFromPreset('{{ $key }}')" class="press" style="font-size:0.72rem;padding:0.4rem 0.85rem;background:transparent;border:1px solid var(--gold);color:var(--gold);border-radius:0.35rem;font-weight:600;min-height:2.25rem;">
                            Create<span class="sr-only"> the {{ $preset['name'] }} dashboard</span>
                        </button>
                    @else
                        <p style="font-size:0.7rem;color:var(--mist);margin:0;">Connect {{ implode(' or ', $preset['missing']) }} first</p>
                    @endif
                </li>
            @endforeach
        </ul>
    @endforeach
</section>
