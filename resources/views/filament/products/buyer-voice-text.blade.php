@foreach ($texts as $language => $text)<span lang="{{ $language }}" x-show="language === @js($language)" @if (! $loop->first) x-cloak @endif>{{ $text }}</span>@endforeach
