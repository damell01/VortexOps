{{-- Read-only access grid: one row per role, then one per named person. --}}
@php $flags = ['view' => 'View', 'download' => 'Download', 'upload' => 'Upload', 'manage' => 'Manage']; @endphp
<div class="vxfh-access">
    <table>
        <thead><tr><th>Who</th>@foreach ($flags as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach ($roles as $role)
                @php $row = $rows[$role->id] ?? []; @endphp
                <tr wire:key="acc-{{ $role->id }}">
                    <th>{{ \App\FileHub\FileHubRoles::label($role->name) }}</th>
                    @foreach ($flags as $flag => $label)
                        <td><span @class(['vxfh-dot', 'is-on' => $row[$flag] ?? false]) aria-label="{{ ($row[$flag] ?? false) ? 'Yes' : 'No' }}"></span></td>
                    @endforeach
                </tr>
            @endforeach
            @foreach ($people ?? [] as $userId => $name)
                @php $row = $userRows[$userId] ?? []; @endphp
                <tr wire:key="accu-{{ $userId }}">
                    <th>{{ $name }} <small class="vxfh-access-person">person</small></th>
                    @foreach ($flags as $flag => $label)
                        <td><span @class(['vxfh-dot', 'is-on' => $row[$flag] ?? false]) aria-label="{{ ($row[$flag] ?? false) ? 'Yes' : 'No' }}"></span></td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
