{{--
    阅读器正文末尾翻页。参数：$previousUrl、$nextUrl，没有相邻章时为 null。
--}}
@if (filled($previousUrl) || filled($nextUrl))
    <nav data-reader-pager aria-label="章节翻页" style="max-width:42em;margin:1.25rem auto 0;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem">
        @if (filled($previousUrl))
            <x-filament::button tag="a" color="gray" :href="$previousUrl">上一章</x-filament::button>
        @else
            <span></span>
        @endif
        @if (filled($nextUrl))
            <x-filament::button tag="a" :href="$nextUrl">下一章</x-filament::button>
        @endif
    </nav>
@endif
