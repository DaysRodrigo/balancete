<?php

use App\Mcp\BalanceteServer;
use Laravel\Mcp\Facades\Mcp;

// stdio only: `php artisan mcp:start balancete`. No HTTP route.
Mcp::local('balancete', BalanceteServer::class);
