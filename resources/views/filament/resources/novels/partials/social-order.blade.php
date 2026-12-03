{{-- 社会秩序：时代常理、机构职权与时代用语。 --}}
@if ($order === null)
    <p style="color: var(--gray-500); margin: 0">本书还没有社会秩序。旧书或建书时没有开启的书，可以点右上角“新建社会秩序”，之后新开始的章节就按它写和检查。</p>
@else
    <div style="display: grid; gap: 1.25rem">
        <div>
            <h4 style="font-weight: 600; margin: 0 0 .5rem">时代常理</h4>
            <ol style="list-style: decimal; padding-left: 1.5rem; margin: 0; line-height: 1.8">
                @foreach ($order['era_norms'] ?? [] as $norm)
                    <li>{{ $norm }}</li>
                @endforeach
            </ol>
        </div>
        <div>
            <h4 style="font-weight: 600; margin: 0 0 .5rem">机构与身份的职权</h4>
            <div style="display: grid; gap: .75rem; grid-template-columns: repeat(auto-fill, minmax(18rem, 1fr))">
                @foreach ($order['institutions'] ?? [] as $item)
                    <div style="border: 1px solid var(--gray-200); border-radius: .5rem; padding: .75rem; line-height: 1.7">
                        <div style="font-weight: 600">{{ $item['who'] }}</div>
                        <div><span style="color: var(--gray-500)">管得了：</span>{{ $item['can'] }}</div>
                        <div><span style="color: var(--gray-500)">管不了：</span>{{ $item['cannot'] }}</div>
                        <div><span style="color: var(--gray-500)">施压渠道：</span>{{ $item['channel'] }}</div>
                    </div>
                @endforeach
            </div>
        </div>
        <div>
            <h4 style="font-weight: 600; margin: 0 0 .5rem">时代用语</h4>
            <ul style="list-style: disc; padding-left: 1.5rem; margin: 0; line-height: 1.8">
                @if (($order['language']['address'] ?? []) !== [])
                    <li>称谓：{{ implode('；', array_map(fn (array $item): string => '说“'.$item['say'].'”，不说“'.$item['avoid'].'”', $order['language']['address'])) }}</li>
                @endif
                @if (($order['language']['avoid_words'] ?? []) !== [])
                    <li>不用的词：{{ implode('、', $order['language']['avoid_words']) }}</li>
                @endif
                @if (filled($order['language']['money_measure'] ?? null))
                    <li>钱与度量：{{ $order['language']['money_measure'] }}</li>
                @endif
            </ul>
        </div>
    </div>
@endif
