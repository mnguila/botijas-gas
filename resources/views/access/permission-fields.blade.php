@foreach(config('access.areas') as $area)
    @foreach($area['sections'] as $sectionName => $sectionKeys)
        @php($sectionPermissions = $permissions->whereIn('key', $sectionKeys))
        @if($sectionPermissions->isNotEmpty())
        <fieldset class="permission-list"><legend>{{ $area['name'] }} · {{ $sectionName }}</legend>
            @foreach($sectionPermissions as $permission)
                <label class="check"><input type="checkbox" name="permissions[]" value="{{ $permission->id }}" @checked(in_array($permission->id, $selectedPermissionIds))>{{ $permission->label }}</label>
            @endforeach
        </fieldset>
        @endif
    @endforeach
@endforeach
@php($delegationPermissions = $permissions->filter(fn ($permission) => str_starts_with($permission->key, 'access.grant.')))
@if($delegationPermissions->isNotEmpty())
    <fieldset class="permission-list"><legend>Delegação de acessos</legend>
        @foreach($delegationPermissions as $permission)
            <label class="check"><input type="checkbox" name="permissions[]" value="{{ $permission->id }}" @checked(in_array($permission->id, $selectedPermissionIds))>{{ $permission->label }}</label>
        @endforeach
    </fieldset>
@endif
