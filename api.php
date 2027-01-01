<?php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Http, Route};

function sign(int $expires): string {
    $secret = env('JWT_SECRET');
    abort_unless($secret, 500, 'JWT_SECRET is not set');
    return $expires.'.'.hash_hmac('sha256', (string) $expires, $secret.env('ADMIN_PASSWORD'));
}
function admin(Request $r): void {
    $token = (string) $r->bearerToken();
    $expires = (int) $token;
    abort_unless($expires > time() && hash_equals(sign($expires), $token), 401, 'Please log in again');
}
function rows() {
    return DB::table('payments')->orderByDesc('id')
        ->selectRaw('*, created_at as date')->get();
}
function input(Request $r, int $max): array {
    return $r->validate([
        'name' => 'required|string|max:60',
        'phone' => ['required', 'regex:/^254[17]\d{8}$/'],
        'amount' => "required|integer|min:1|max:$max",
        'purpose' => 'required|string|max:100',
    ]);
}
function save(array $row): void {
    DB::table('payments')->insert($row + ['created_at' => now('Africa/Nairobi'), 'updated_at' => now('Africa/Nairobi')]);
}
function daraja() {
    $base = 'https://sandbox.safaricom.co.ke';
    // Reuse the token; Safaricom tokens last about an hour.
    $token = Cache::remember('daraja_token', 3000, fn () => Http::withBasicAuth(env('MPESA_KEY'), env('MPESA_SECRET'))
        ->get("$base/oauth/v1/generate?grant_type=client_credentials")->throw()->json('access_token'));
    return Http::withToken($token)->baseUrl($base);
}
function signed(): array {
    $code = env('MPESA_SHORTCODE');
    $time = now('Africa/Nairobi')->format('YmdHis');
    return ['BusinessShortCode' => $code, 'Timestamp' => $time,
        'Password' => base64_encode($code.env('MPESA_PASSKEY').$time)];
}

Route::post('/login', function (Request $r) {
    $ok = env('ADMIN_PASSWORD')
        && $r->input('email') === env('ADMIN_EMAIL')
        && hash_equals(env('ADMIN_PASSWORD'), (string) $r->input('password'));
    abort_unless($ok, 401, 'Wrong email or password');
    return ['token' => sign(time() + 8 * 3600)];
})->middleware('throttle:5,1');

Route::get('/transactions', function (Request $r) {
    admin($r);
    return rows();
});

Route::post('/pay', function (Request $r) {
    admin($r);
    $d = input($r, (int) env('MAX_PROMPT', 10));
    $res = daraja()->post('/mpesa/stkpush/v1/processrequest', signed() + [
        'TransactionType' => 'CustomerPayBillOnline',
        'Amount' => (int) $d['amount'], 'PartyA' => $d['phone'],
        'PartyB' => env('MPESA_SHORTCODE'), 'PhoneNumber' => $d['phone'],
        'CallBackURL' => env('MPESA_CALLBACK_URL'),
        'AccountReference' => 'WorldWays', 'TransactionDesc' => 'Payment',
    ]);
    abort_if($res->failed(), 422, $res->json('errorMessage') ?? 'Safaricom rejected the request');
    save($d + ['type' => 'in', 'channel' => 'Payment prompt', 'status' => 'Pending',
        'checkout_id' => $res->json('CheckoutRequestID')]);
    return rows();
});

Route::post('/check', function (Request $r) {
    admin($r);
    foreach (DB::table('payments')->where(fn ($q) => $q->where('status', 'Pending')
        ->orWhere('code', 'like', '%still under processing%'))->latest('id')->limit(5)->get() as $p) {
        try {
            $res = daraja()->post('/mpesa/stkpushquery/v1/query', signed() + ['CheckoutRequestID' => $p->checkout_id]);
        } catch (\Throwable $e) {
            report($e);
            break; // Safaricom is unavailable: keep records pending and try later.
        }
        $code = $res->json('ResultCode');
        // 4999 means the customer has not finished yet, so keep it pending.
        if ($code === null || (string) $code === '4999') {
            DB::table('payments')->where('id', $p->id)->update(['status' => 'Pending', 'code' => '-']);
            continue;
        }
        $paid = (string) $code === '0';
        DB::table('payments')->where('id', $p->id)->update(
            ['status' => $paid ? 'Paid' : 'Failed']
            + ($paid ? ['code' => $p->code === '-' || str_contains($p->code, 'processing') ? '-' : $p->code] : ['code' => mb_substr((string) $res->json('ResultDesc'), 0, 250)])
        );
    }
    return rows();
});

// Records the withdrawal only. B2C payout is not connected, so no money is sent.
Route::post('/withdraw', function (Request $r) {
    admin($r);
    $d = input($r, 1000000);
    Cache::lock('withdraw', 10)->block(5, function () use ($d) {
        $in = DB::table('payments')->where('type', 'in')->where('status', 'Paid')->sum('amount');
        $out = DB::table('payments')->where('type', 'out')->sum('amount');
        abort_if($d['amount'] > $in - $out, 422, 'Amount is more than your balance');
        save($d + ['type' => 'out', 'channel' => 'Withdrawal', 'status' => 'Recorded', 'code' => '-']);
    });
    return rows();
});

// Safaricom posts the prompt result here, including the receipt code.
Route::post('/callback/{secret}', function (Request $r, string $secret) {
    abort_unless(env('CALLBACK_SECRET') && hash_equals(env('CALLBACK_SECRET'), $secret), 404);
    $c = $r->input('Body.stkCallback', []);
    $items = collect($c['CallbackMetadata']['Item'] ?? [])->pluck('Value', 'Name');
    $update = ['status' => (string) ($c['ResultCode'] ?? '') === '0' ? 'Paid' : 'Failed'];
    if ($items->has('MpesaReceiptNumber')) $update['code'] = $items['MpesaReceiptNumber'];
    if ($update['status'] === 'Failed') $update['code'] = mb_substr($c['ResultDesc'] ?? 'No reason given', 0, 250);
    DB::table('payments')->where('checkout_id', $c['CheckoutRequestID'] ?? '')->update($update);
    return ['ResultCode' => 0, 'ResultDesc' => 'Accepted'];
});
