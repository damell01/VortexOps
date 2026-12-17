{{-- Role access grid. Editable rows bind to accessRows on the page. --}}
@php $flags = ['view' => 'View', 'download' => 'Download', 'upload' => 'Upload', 'manage' => 'Manage']; @endphp
<div class="vxfh-access">
    <table>
        <thead><tr><th>Role</th>@foreach ($flags as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach ($roles as $role)
                @php $row = $rows[$role->id] ?? []; @endphp
                <tr wire:key="acc-{{ $role->id }}">
                    <th>{{ \App\FileHub\FileHubRoles::label($role->name) }}</th>
                    @foreach ($flags as $flag => $label)
                        <td>
                            @if ($editable)
                                <label class="vxfh-tick"><input type="checkbox" wire:model.live="accessRows.{{ $role->id }}.{{ $flag }}" @disabled($disabled ?? false) aria-label="{{ $label }} for {{ \App\FileHub\FileHubRoles::label($role->name) }}"><span></span></label>
                            @else
                                <span @class(['vxfh-dot', 'is-on' => $row[$flag] ?? false]) aria-label="{{ ($row[$flag] ?? false) ? 'Yes' : 'No' }}"></span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
