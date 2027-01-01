<?php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Http, Route};

// Sandbox demo only: no login, payments kept in the cache.
function daraja() {
    $base = 'https://sandbox.safaricom.co.ke';
    $token = Http::withBasicAuth(env('MPESA_KEY'), env('MPESA_SECRET'))
        ->get("$base/oauth/v1/generate?grant_type=client_credentials")
        ->throw()->json('access_token');
    return Http::withToken($token)->baseUrl($base);
}

function signed(): array {
    $code = env('MPESA_SHORTCODE');
    $time = now('Africa/Nairobi')->format('YmdHis');
    return ['BusinessShortCode' => $code, 'Timestamp' => $time,
        'Password' => base64_encode($code . env('MPESA_PASSKEY') . $time)];
}

Route::post('/pay', function (Request $r) {
    $d = $r->validate([
        'name' => 'required|string|max:60',
        'phone' => ['required', 'regex:/^254[17]\d{8}$/'],
        'amount' => 'required|integer|min:1|max:10',
    ]);
    $res = daraja()->post('/mpesa/stkpush/v1/processrequest', signed() + [
        'TransactionType' => 'CustomerPayBillOnline',
        'Amount' => $d['amount'], 'PartyA' => $d['phone'],
        'PartyB' => env('MPESA_SHORTCODE'), 'PhoneNumber' => $d['phone'],
        'CallBackURL' => env('MPESA_CALLBACK_URL'),
        'AccountReference' => 'WorldWays', 'TransactionDesc' => 'Demo',
    ]);
    if ($res->failed()) {
        return response()->json(['message' => $res->json('errorMessage', 'Safaricom rejected the request')], 422);
    }
    $list = Cache::get('payments', []);
    array_unshift($list, $d + ['id' => $res->json('CheckoutRequestID'), 'status' => 'Pending']);
    Cache::forever('payments', $list);
    return $list;
});

Route::get('/payments', fn () => Cache::get('payments', []));

Route::post('/check/{id}', function (string $id) {
    $list = Cache::get('payments', []);
    $res = daraja()->post('/mpesa/stkpushquery/v1/query', signed() + ['CheckoutRequestID' => $id]);
    $code = $res->json('ResultCode');
    if ($code !== null) {
        foreach ($list as &$p) {
            if ($p['id'] === $id) $p['status'] = (string) $code === '0' ? 'Paid' : $res->json('ResultDesc', 'Failed');
        }
        unset($p);
        Cache::forever('payments', $list);
    }
    return $list;
});
