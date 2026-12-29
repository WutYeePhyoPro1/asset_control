<?php

namespace App\Services\Ums;

use Pro1\UmsIntegration\Contracts\UserAccessChecker;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AssetControlUserAccessChecker implements UserAccessChecker
{
    public function checkAccess(string $empCode): array
    {
        $user = EmployeeAccount::find($empCode);
        $status = $user === null ? 'not_found' : match ((string) $user->status) {
            '1' => $user->roles()->where('guard_name', 'web')->exists() ? 'active' : 'inactive',
            '0' => 'inactive',
            default => throw new HttpException(409, 'Unexpected account status.'),
        };

        return [
            'emp_code' => $empCode,
            'account_status' => $status,
            'has_access' => $status === 'active',
        ];
    }
}
