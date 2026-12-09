@props(['value' => null, 'tz' => null])
@if($value)<span data-order="{{ $value->getTimestamp() }}" title="{{ $value->toIso8601ZuluString() }}">{{ \App\Support\Format::dt($value, $tz) }}</span>@else<span data-order="0">–</span>@endif
