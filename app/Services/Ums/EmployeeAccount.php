<?php

namespace App\Services\Ums;

use App\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class EmployeeAccount
{
    public static function find(string $code, bool $forUpdate = false): ?User
    {
        $query = User::where('emp_code', $code);
        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $users = $query->limit(2)->get();
        if ($users->count() > 1) {
            throw new HttpException(409, 'Duplicate employee accounts found.');
        }

        return $users->first();
    }
}
