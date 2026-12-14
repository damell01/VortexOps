@foreach($nodes as $node)
    @php
        $id = $prefix.'-'.$loop->index;
        $row = $node['row'] ?? null;
        $group = $row === null;
    @endphp
    <tr @if($parents !== []) x-cloak x-show="@js($parents).every(id => expanded[id])" @endif
        @if($group) class="accounting-sheet-subtotal" data-sheet-group="{{ $id }}" @endif>
        <td class="accounting-sheet-index" aria-hidden="true"></td>
        @foreach($headings as $key=>$name)
            @if($key === 'title' && $levels !== [])
                <th scope="row" @class(['accounting-sheet-tree-cell','accounting-sheet-tree-child'=>$depth>0]) style="--sheet-depth:{{ $depth }}">
                    @if($group)
                        <button type="button" @click="expanded['{{ $id }}']=!expanded['{{ $id }}']" :aria-expanded="!!expanded['{{ $id }}']">
                            <span class="accounting-sheet-expander" aria-hidden="true" x-text="expanded['{{ $id }}']?'−':'+'">+</span> {{ $node['label'] }}
                        </button>
                    @else
                        {{ $row->title }}
                    @endif
                </th>
            @elseif(array_key_exists($key,$totals))
                <td class="accounting-sheet-number">{{ $format($group ? $node['totals'][$key] : ($row->$key ?? null),$key) }}</td>
            @else
                <td>{{ $key === 'date' && !empty($row->date) ? \Illuminate\Support\Carbon::parse($row->date)->format('M j, Y') : ($row->$key ?? '—') }}</td>
            @endif
        @endforeach
    </tr>
    @if($group)
        @include('accounting.sales-workbook-rows',['nodes'=>$node['children'],'parents'=>[...$parents,$id],'depth'=>$depth+1,'prefix'=>$id])
    @endif
@endforeach
