<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Sales\SalesPace;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/** Today's or this week's work per person and per team beside what the month's goal asks of those days. */
class SalesPaceController extends Controller
{
    public function index(Request $request, SalesPace $pace)
    {
        $user = $request->user();
        abort_if($user->isExternal(), 403);

        return ApiResponse::success($pace->build($user, $request->query('window') === 'week' ? 'week' : 'day'));
    }
}
