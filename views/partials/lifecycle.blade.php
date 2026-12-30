@if ($lifecycle?->ended())
    <span class="badge danger" title="No security fixes since {{ $lifecycle->endOfLife->format('j F Y') }}">end of life</span>
@elseif ($lifecycle?->endsSoon())
    <span class="badge warning" title="No security fixes after this date">{{ ($dateShown ?? false) ? 'ends soon' : 'ends '.$lifecycle->endOfLife->format('j M Y') }}</span>
@endif
