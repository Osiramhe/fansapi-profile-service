<?php

namespace App\Contracts;

use App\Models\Account;

interface OnlyFansClient
{
    public function fetchProfile(Account $account): array;
}
