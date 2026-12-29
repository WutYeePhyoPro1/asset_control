<?php

namespace App\Services\Ums;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Pro1\UmsIntegration\Contracts\UserLifecycle;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AssetControlUserLifecycle implements UserLifecycle
{
    public function activate(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $code = $data['emp_code'];
            $user = EmployeeAccount::find($code, forUpdate: true);
            $created = $user === null;

            if ($created && empty($data['employee'])) {
                throw new HttpException(422, 'Employee information is required for a new user.');
            }

            $role = $this->resolveMapping(
                Role::where('guard_name', 'web')->whereRaw('LOWER(name) = ?', [mb_strtolower($data['role_name'])]),
                'Role'
            );
            // Asset Control stores one branch, in the order supplied by UMS.
            $branch = $this->resolveMapping(
                Branch::where('branch_code', head($data['branch_shortcodes'])),
                'Branch'
            );

            if ($created) {
                $user = new User;
                $user->emp_code = $code;
                $user->password = Hash::make($code);
            }

            if (isset($data['employee'])) {
                $user->name = $data['employee']['name'];
                $user->department = $data['employee']['department'];
            }

            // Legacy views still use type to grant superadmin controls.
            if ($user->type !== null) {
                $user->type = $role->name;
            }

            $user->branch_id = $branch->id;
            $user->status = '1';
            $user->save();
            $user->syncRoles($role);

            return ['created' => $created, 'emp_code' => $code, 'status' => 1];
        });
    }

    public function deactivate(string $empCode): array
    {
        return DB::transaction(function () use ($empCode) {
            $user = EmployeeAccount::find($empCode, forUpdate: true);
            if (! $user) {
                throw new HttpException(404, 'User not found.');
            }

            $alreadyInactive = (string) $user->status === '0';
            if (! $alreadyInactive || $user->remember_token !== null) {
                $user->status = '0';
                $user->setRememberToken(null);
                $user->save();
            }

            return ['already_inactive' => $alreadyInactive, 'emp_code' => $empCode, 'status' => 0];
        });
    }

    private function resolveMapping(Builder $query, string $label): Model
    {
        $matches = $query->limit(2)->get();
        if ($matches->isEmpty()) {
            throw new HttpException(422, "{$label} not found.");
        }
        if ($matches->count() > 1) {
            throw new HttpException(409, "Duplicate {$label} mapping.");
        }

        return $matches->first();
    }
}
