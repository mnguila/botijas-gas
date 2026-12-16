<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SalesPointAssignmentController extends Controller
{
    public function index()
    {
        return view('sales.points', [
            'users' => User::with('salesLocation')->where('is_super_admin', false)
                ->where(function ($query) {
                    $query->whereNotNull('sales_location_id')
                        ->orWhereHas('directPermissions', fn ($permissions) => $permissions->where('key', 'sales.unit.create'))
                        ->orWhereHas('groups.permissions', fn ($permissions) => $permissions->where('key', 'sales.unit.create'))
                        ->orWhereHas('directPermissions', fn ($permissions) => $permissions->where('key', 'sales.wholesale.create'))
                        ->orWhereHas('groups.permissions', fn ($permissions) => $permissions->where('key', 'sales.wholesale.create'))
                        ->orWhereHas('directPermissions', fn ($permissions) => $permissions->where('key', 'sales.closings.manage'))
                        ->orWhereHas('groups.permissions', fn ($permissions) => $permissions->where('key', 'sales.closings.manage'));
                })->orderBy('name')->get(),
            'salesPoints' => Location::where('is_sales_point', true)->whereIn('kind', ['physical', 'warehouse'])->where('is_active', true)->orderBy('kind')->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, User $user)
    {
        abort_if($user->is_super_admin, 403);
        $data = $request->validate([
            'sales_location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_sales_point', true)->whereIn('kind', ['physical', 'warehouse'])->where('is_active', true)],
        ]);
        $point = ! empty($data['sales_location_id']) ? Location::findOrFail($data['sales_location_id']) : null;
        abort_if($point && ($point->kind === 'warehouse'
            ? ! ($user->canRegisterSales() || $user->hasPermission('sales.closings.manage'))
            : ! $user->hasPermission('sales.unit.create')), 403);

        $user->update(['sales_location_id' => $data['sales_location_id'] ?? null]);

        return redirect()->route('sales.points.index')->with('success', 'Posto atribuído atualizado.');
    }
}
