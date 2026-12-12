<?php

use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductDocument;
use App\Models\ProductDocumentShare;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Sample;
use App\Models\Tenant;
use App\Models\Transporter;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Spatie\Permission\Models\Role;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

function p22Tenant(string $suffix, bool $isActive = true): Tenant
{
    return Tenant::create([
        'name' => "Phase22 Tenant {$suffix}",
        'slug' => "phase22-{$suffix}-".uniqid(),
        'industry' => 'Agro Processing',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'tax_id_number' => '24AAACT1234Z1Z5',
        'state' => 'Gujarat',
        'is_active' => $isActive,
    ]);
}

function p22User(?Tenant $tenant, string $spatieRole = 'ADMIN', bool $isActive = true): User
{
    $user = User::provision([
        'name' => "{$spatieRole} User ".uniqid(),
        'email' => strtolower($spatieRole).'_'.uniqid().'@example.com',
        'password' => bcrypt('password123'),
    ], [
        'tenant_id' => $tenant?->id,
        'role' => 'ADMIN',
        'is_active' => $isActive,
    ]);

    Role::firstOrCreate(['name' => $spatieRole, 'guard_name' => 'web']);
    $user->syncRoles([$spatieRole]);

    if ($tenant) {
        $tenant->users()->syncWithoutDetaching([
            $user->id => [
                'role' => $spatieRole,
                'is_default' => true,
            ],
        ]);
    }

    return $user;
}

function p22PasskeyForUser(User $user): Passkey
{
    $credId = Base64UrlSafe::encodeUnpadded('passkey-cred-'.$user->id.'-'.uniqid());

    $passkey = new Passkey([
        'name' => 'Test YubiKey',
        'credential_id' => $credId,
        'credential' => [
            'publicKeyCredentialId' => $credId,
            'type' => 'public-key',
            'transports' => ['internal'],
            'attestationType' => 'none',
            'trustPath' => ['type' => 'Webauthn\\TrustPath\\EmptyTrustPath'],
            'aaguid' => '00000000-0000-0000-0000-000000000000',
            'credentialPublicKey' => Base64UrlSafe::encodeUnpadded('dummy-cose-key'),
            'userHandle' => Base64UrlSafe::encodeUnpadded((string) $user->id),
            'counter' => 0,
        ],
    ]);
    $passkey->user_id = $user->id;
    $passkey->save();

    return $passkey;
}

function p22DummyWebAuthnPayload(string $challengeB64Url = 'dGVzdC1jaGFsbGVuZ2U'): array
{
    $credId = Base64UrlSafe::encodeUnpadded('test-cred-id');
    $clientData = Base64UrlSafe::encodeUnpadded(json_encode([
        'type' => 'webauthn.get',
        'challenge' => $challengeB64Url,
        'origin' => 'http://localhost',
    ]));
    // 37 bytes minimum authenticatorData (32 rpIdHash + 1 flags + 4 signCount)
    $authData = Base64UrlSafe::encodeUnpadded(str_repeat("\x00", 32)."\x05\x00\x00\x00\x01");
    $sig = Base64UrlSafe::encodeUnpadded(str_repeat("\x01", 64));

    return [
        'credential' => [
            'id' => $credId,
            'rawId' => $credId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $clientData,
                'authenticatorData' => $authData,
                'signature' => $sig,
                'userHandle' => Base64UrlSafe::encodeUnpadded('1'),
            ],
        ],
        'remember' => false,
    ];
}

afterEach(function () {
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO);
    config(['trustedproxy.proxies' => []]);
});

// =========================================================================
// 1. PASSKEY AUTHENTICATION HARDENING
// =========================================================================

test('User implements PasskeyUser and Passkeys::allowsLogin rejects inactive, unbound, and inactive-tenant accounts before session login', function () {
    $activeTenant = p22Tenant('pk-active', true);
    $inactiveTenant = p22Tenant('pk-inactive-tenant', false);

    $activeUser = p22User($activeTenant, 'ADMIN', true);
    $inactiveUser = p22User($activeTenant, 'ADMIN', false);
    $noTenantUser = p22User(null, 'ADMIN', true);
    $inactiveTenantUser = p22User($inactiveTenant, 'ADMIN', true);

    expect($activeUser)->toBeInstanceOf(PasskeyUser::class);

    $activePasskey = p22PasskeyForUser($activeUser);
    $inactivePasskey = p22PasskeyForUser($inactiveUser);
    $noTenantPasskey = p22PasskeyForUser($noTenantUser);
    $inactiveTenantPasskey = p22PasskeyForUser($inactiveTenantUser);

    $request = Request::create('/passkeys/login', 'POST');

    expect(Passkeys::allowsLogin($request, $activePasskey))->toBeTrue();
    expect(Passkeys::allowsLogin($request, $inactivePasskey))->toBeFalse();
    expect(Passkeys::allowsLogin($request, $noTenantPasskey))->toBeFalse();
    expect(Passkeys::allowsLogin($request, $inactiveTenantPasskey))->toBeFalse();
});

test('POST /passkeys/login rejects inactive or invalid-tenant passkey holders before establishing session', function () {
    $activeTenant = p22Tenant('pk-http-active', true);
    $inactiveTenant = p22Tenant('pk-http-inactive-tenant', false);

    $inactiveUser = p22User($activeTenant, 'ADMIN', false);
    $inactiveTenantUser = p22User($inactiveTenant, 'ADMIN', true);
    $noTenantUser = p22User(null, 'ADMIN', true);
    $validUser = p22User($activeTenant, 'ADMIN', true);

    foreach ([$inactiveUser, $inactiveTenantUser, $noTenantUser] as $blockedUser) {
        $passkey = p22PasskeyForUser($blockedUser);

        app()->instance(VerifyPasskey::class, new class($passkey) extends VerifyPasskey
        {
            public function __construct(private Passkey $stubPasskey) {}

            public function __invoke(
                PublicKeyCredential $credential,
                PublicKeyCredentialRequestOptions $options,
                ?PasskeyUser $user = null
            ): Passkey {
                return $this->stubPasskey->load('user');
            }
        });

        $optionsResponse = $this->getJson(route('passkey.login-options'));
        $optionsResponse->assertOk();
        $challenge = $optionsResponse->json('options.challenge');

        $loginResponse = $this->postJson(route('passkey.login'), p22DummyWebAuthnPayload($challenge));
        $loginResponse->assertStatus(422)
            ->assertJsonValidationErrors('credential');
        $this->assertGuest();

        // Subsequent replay with same single-use session options fails cleanly
        $replayResponse = $this->postJson(route('passkey.login'), p22DummyWebAuthnPayload($challenge));
        $replayResponse->assertStatus(422);
        $this->assertGuest();
    }

    // Active user on active tenant succeeds and establishes session
    $validPasskey = p22PasskeyForUser($validUser);
    app()->instance(VerifyPasskey::class, new class($validPasskey) extends VerifyPasskey
    {
        public function __construct(private Passkey $stubPasskey) {}

        public function __invoke(
            PublicKeyCredential $credential,
            PublicKeyCredentialRequestOptions $options,
            ?PasskeyUser $user = null
        ): Passkey {
            return $this->stubPasskey->load('user');
        }
    });

    $validOpts = $this->getJson(route('passkey.login-options'));
    $validChallenge = $validOpts->json('options.challenge');

    $okResponse = $this->postJson(route('passkey.login'), p22DummyWebAuthnPayload($validChallenge));
    expect($okResponse->getStatusCode())->toBeIn([200, 204, 302]);
    $this->assertAuthenticatedAs($validUser);
});

test('POST /passkeys/login fails closed on missing options or forged assertion without VerifyPasskey mock', function () {
    $missingSession = $this->postJson(route('passkey.login'), p22DummyWebAuthnPayload());
    $missingSession->assertStatus(422);
    $this->assertGuest();

    $opts = $this->getJson(route('passkey.login-options'));
    $opts->assertOk();
    $challenge = $opts->json('options.challenge');

    $forged = $this->postJson(route('passkey.login'), p22DummyWebAuthnPayload($challenge));
    $forged->assertStatus(422);
    $this->assertGuest();
});

// =========================================================================
// 2. 2FA SECRET & RECOVERY CODE EXPOSURE HARDENING
// =========================================================================

test('GET /profile never renders raw TOTP secret, QR SVG, or recovery codes in ordinary HTML', function () {
    $tenant = p22Tenant('2fa-redact');
    $user = p22User($tenant, 'ADMIN', true);

    $plainSecret = 'JBSWY3DPEHPK3PXP';
    $recoveryCodes = ['RECOV-11111-AAAAA', 'RECOV-22222-BBBBB'];

    // Pending setup (unconfirmed)
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($plainSecret),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($recoveryCodes)),
        'two_factor_confirmed_at' => null,
    ])->save();

    $pendingResp = $this->actingAs($user)->get(route('profile'));
    $pendingResp->assertOk();
    $pendingResp->assertDontSee($plainSecret, false);
    $pendingResp->assertDontSee('otpauth://', false);
    $pendingResp->assertDontSee('RECOV-11111-AAAAA', false);
    $pendingResp->assertDontSee('<svg xmlns="http://www.w3.org/2000/svg"', false);

    // Confirmed active 2FA
    $user->forceFill([
        'two_factor_confirmed_at' => now(),
    ])->save();

    $activeResp = $this->actingAs($user)->get(route('profile'));
    $activeResp->assertOk();
    $activeResp->assertDontSee($plainSecret, false);
    $activeResp->assertDontSee('RECOV-11111-AAAAA', false);
    $activeResp->assertDontSee('RECOV-22222-BBBBB', false);
});

test('2FA secrets, QR code, recovery codes, regenerate, and disable enforce password confirmation before access', function () {
    $tenant = p22Tenant('2fa-confirm');
    $user = p22User($tenant, 'ADMIN', true);

    $plainSecret = 'JBSWY3DPEHPK3PXP';
    $recoveryCodes = ['RECOV-33333-CCCCC', 'RECOV-44444-DDDDD'];

    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($plainSecret),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($recoveryCodes)),
        'two_factor_confirmed_at' => now(),
    ])->save();

    // Without recent password confirmation, Fortify rejects with 423 (JSON) / 302 (HTML)
    $this->actingAs($user)->getJson('/user/two-factor-secret-key')->assertStatus(423);
    $this->actingAs($user)->getJson('/user/two-factor-qr-code')->assertStatus(423);
    $this->actingAs($user)->getJson('/user/two-factor-recovery-codes')->assertStatus(423);
    $this->actingAs($user)->post('/user/two-factor-recovery-codes')->assertRedirect(route('password.confirm'));
    $this->actingAs($user)->delete('/user/two-factor-authentication')->assertRedirect(route('password.confirm'));

    expect($user->fresh()->two_factor_secret)->not->toBeNull();

    // Confirm password
    $this->actingAs($user)->post('/user/confirm-password', [
        'password' => 'password123',
    ])->assertRedirect();

    $this->actingAs($user)->getJson('/user/two-factor-secret-key')
        ->assertOk()
        ->assertJson(['secretKey' => $plainSecret]);

    $this->actingAs($user)->getJson('/user/two-factor-qr-code')
        ->assertOk()
        ->assertJsonStructure(['svg', 'url']);

    $this->actingAs($user)->getJson('/user/two-factor-recovery-codes')
        ->assertOk()
        ->assertJson($recoveryCodes);

    $this->actingAs($user)->delete('/user/two-factor-authentication')
        ->assertRedirect();
    expect($user->fresh()->two_factor_secret)->toBeNull();
});

// =========================================================================
// 3. PUBLIC DOCUMENT SHARE PIN RATE LIMITING, EXPIRY & SESSION BINDING
// =========================================================================

test('Public share verify enforces throttle:share-pin, rejects expired links, prevents enumeration, and invalidates stale password_hash sessions', function () {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);

    $tenant = p22Tenant('share-sec');
    $user = p22User($tenant, 'ADMIN', true);

    $product = null;
    $doc = null;
    $share = null;

    TenantManager::runAsTenant($tenant->id, function () use ($tenant, $user, &$product, &$doc, &$share) {
        $cat = ProductCategory::create([
            'tenant_id' => $tenant->id,
            'name' => 'Test Cat',
            'slug' => 'test-cat-'.uniqid(),
        ]);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'product_code' => 'SH-SKU-'.rand(1000, 9999),
            'product_name' => 'Protected Garlic Powder',
            'hsn_code' => '07129090',
            'standard_rate' => 120.00,
            'tax_rate' => 5.00,
            'is_active' => true,
        ]);

        Storage::disk('local')->put("tenants/{$tenant->id}/products/{$product->id}/coa.txt", 'Secret COA Data');

        $doc = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_COA,
            'title' => 'COA Report',
            'file_name' => 'coa.txt',
            'file_path' => "tenants/{$tenant->id}/products/{$product->id}/coa.txt",
            'mime_type' => 'text/plain',
            'file_size' => 15,
            'version' => 1,
            'is_latest' => true,
        ]);

        $share = ProductDocumentShare::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'share_token' => 'tok-'.bin2hex(random_bytes(12)),
            'title' => 'Buyer Vault',
            'selected_document_ids' => [$doc->id],
            'password_hash' => Hash::make('Pin-Alpha-1'),
            'expires_at' => now()->addDays(2),
            'created_by_user_id' => $user->id,
        ]);
    });

    // Verify route middleware explicitly carries throttle:share-pin
    $verifyRoute = Route::getRoutes()->getByName('products.documents.shared.verify');
    expect($verifyRoute)->not->toBeNull();
    expect($verifyRoute->gatherMiddleware())->toContain('throttle:share-pin');

    // Locked initially
    $this->get(route('products.documents.shared.download', [$share->share_token, $doc->id]))
        ->assertStatus(403);

    // Unlock cleanly with correct PIN first (from fresh IP 198.51.100.10)
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
        ->post(route('products.documents.shared.verify', $share->share_token), ['password' => 'Pin-Alpha-1'])
        ->assertRedirect(route('products.documents.shared', $share->share_token));

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
        ->get(route('products.documents.shared.download', [$share->share_token, $doc->id]))
        ->assertOk();

    // Rotate share PIN -> existing session unlock signature MUST be invalidated immediately
    $share->update(['password_hash' => Hash::make('Pin-Beta-2')]);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
        ->get(route('products.documents.shared.download', [$share->share_token, $doc->id]))
        ->assertStatus(403);

    // Failed attempts return generic error and trigger 429 on 6th request per share+IP
    for ($i = 1; $i <= 5; $i++) {
        $resp = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.55'])
            ->post(route('products.documents.shared.verify', $share->share_token), ['password' => 'WrongPin']);
        $resp->assertRedirect();
        $resp->assertSessionHas('error', 'Invalid access credentials.');
    }

    $throttled = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.55'])
        ->post(route('products.documents.shared.verify', $share->share_token), ['password' => 'Pin-Beta-2']);
    $throttled->assertStatus(429);

    // Expired share returns 410 on verify (even with right PIN from fresh IP)
    $share->update(['expires_at' => now()->subMinute()]);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
        ->post(route('products.documents.shared.verify', $share->share_token), ['password' => 'Pin-Beta-2'])
        ->assertStatus(410);
});

// =========================================================================
// 4. BLADE XSS & INLINE ATTRIBUTE ESCAPING
// =========================================================================

test('Blade views safely encode quotes and script tags inside inline JS attributes via @js', function () {
    $tenant = p22Tenant('xss');
    $user = p22User($tenant, 'ADMIN', true);

    $xssPayload = "O'Reilly\";alert('XSS_P22');//<script>alert(1)</script>";

    $customer = null;
    $product = null;
    $shipment = null;
    $order = null;
    $invoice = null;
    $doc = null;
    $share = null;

    TenantManager::runAsTenant($tenant->id, function () use (
        $tenant, $user, $xssPayload, &$customer, &$product, &$shipment, &$order, &$invoice, &$doc, &$share
    ) {
        $cat = ProductCategory::create([
            'tenant_id' => $tenant->id,
            'name' => 'Spices',
            'slug' => 'spices-'.uniqid(),
        ]);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'product_code' => 'XSS-SKU-1',
            'product_name' => $xssPayload,
            'hsn_code' => '07122000',
            'standard_rate' => 100.00,
            'tax_rate' => 5.00,
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'tenant_id' => $tenant->id,
            'customer_code' => 'CUST-XSS-1',
            'company_name' => $xssPayload,
            'trade_name' => $xssPayload,
            'gst_number' => '24AAACX1234Z1Z5',
            'city' => 'Mahuva',
            'state' => 'Gujarat',
            'payment_terms_days' => 30,
        ]);

        Vendor::create([
            'tenant_id' => $tenant->id,
            'company_name' => $xssPayload,
            'state' => 'Gujarat',
        ]);

        Transporter::create([
            'tenant_id' => $tenant->id,
            'transporter_name' => $xssPayload,
        ]);

        $order = SalesOrder::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'order_number' => $xssPayload,
            'po_number' => 'PO-XSS-1',
            'order_date' => Carbon::today(),
            'subtotal' => 1000.00,
            'tax_amount' => 0.00,
            'total_amount' => 1000.00,
            'balance_amount' => 1000.00,
            'status' => 'CONFIRMED',
        ]);

        $orderItem = SalesOrderItem::create([
            'tenant_id' => $tenant->id,
            'sales_order_id' => $order->id,
            'product_id' => $product->id,
            'order_qty' => 10.00,
            'rate' => 100.00,
            'order_value' => 1000.00,
            'shipped_qty' => 10.00,
            'balance_qty' => 0.00,
            'status' => 'SHIPPED',
        ]);

        $shipment = CommercialShipment::create([
            'tenant_id' => $tenant->id,
            'sales_order_id' => $order->id,
            'shipment_number' => 'SHP-XSS-1',
            'lr_number' => $xssPayload,
            'transporter' => $xssPayload,
            'tracking_url' => 'https://track.example.com/123',
            'shipment_date' => Carbon::today(),
            'freight_payment_type' => 'TO_PAY',
            'status' => 'DISPATCHED',
        ]);

        CommercialShipmentItem::create([
            'tenant_id' => $tenant->id,
            'commercial_shipment_id' => $shipment->id,
            'sales_order_item_id' => $orderItem->id,
            'quantity' => 10.00,
            'unit_value' => 100.00,
            'total_value' => 1000.00,
        ]);

        $invoice = Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'sales_order_id' => $order->id,
            'commercial_shipment_id' => $shipment->id,
            'invoice_number' => $xssPayload,
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(30),
            'material_subtotal' => 1000.00,
            'freight_amount' => 0.00,
            'subtotal' => 1000.00,
            'gst_amount' => 50.00,
            'total_amount' => 1050.00,
            'amount_received' => 0.00,
            'status' => 'UNPAID',
        ]);

        InvoiceItem::create([
            'tenant_id' => $tenant->id,
            'invoice_id' => $invoice->id,
            'product_id' => $product->id,
            'description' => 'Item',
            'quantity' => 10.00,
            'rate' => 100.00,
            'total' => 1000.00,
        ]);

        FollowupTask::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'due_date' => Carbon::today(),
            'reason' => $xssPayload,
            'next_action' => 'Follow up call',
            'status' => 'PENDING',
        ]);

        Sample::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'sample_number' => 'SMP-XSS-1',
            'quantity' => 250,
            'uom' => 'GMS',
            'awb_number' => 'BD-123',
            'delivery_status' => 'IN_TRANSIT',
            'remarks' => $xssPayload,
        ]);

        $doc = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_COA,
            'title' => 'COA',
            'file_name' => $xssPayload.'.pdf',
            'file_path' => "tenants/{$tenant->id}/products/{$product->id}/doc.pdf",
            'mime_type' => 'application/pdf',
            'file_size' => 128,
            'version' => 1,
            'is_latest' => true,
        ]);

        $share = ProductDocumentShare::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'share_token' => 'xss-tok-'.bin2hex(random_bytes(8)),
            'title' => 'Public Pack',
            'selected_document_ids' => [$doc->id],
            'created_by_user_id' => $user->id,
        ]);
    });

    $routes = [
        route('dashboard'),
        route('customers.show', $customer->id),
        route('products.index'),
        route('products.show', $product->id),
        route('vendors.index'),
        route('transporters.index'),
        route('shipments.index'),
        route('orders.index'),
        route('invoices.index'),
        route('tasks.index'),
        route('samples.index'),
    ];

    foreach ($routes as $url) {
        $resp = $this->actingAs($user)->get($url);
        $resp->assertOk();
        $resp->assertDontSee('<script>alert(1)</script>', false);
        $resp->assertDontSee("';alert('XSS_P22')", false);
    }

    $sharedResp = $this->get(route('products.documents.shared', $share->share_token));
    $sharedResp->assertOk();
    $sharedResp->assertDontSee('<script>alert(1)</script>', false);
    $sharedResp->assertDontSee("';alert('XSS_P22')", false);
});

// =========================================================================
// 5. TRUSTED PROXY SPOOFING RESISTANCE
// =========================================================================

test('TrustProxies fails closed by default and only trusts explicitly configured proxy IPs', function () {
    Route::middleware([TrustProxies::class])->get('/_test/proxy-check', function (Request $request) {
        return response()->json([
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
            'host' => $request->getHttpHost(),
        ]);
    });

    expect(config('trustedproxy.proxies'))->toBe([]);

    // Default config: spoofed headers from client 203.0.113.50 are ignored
    $spoofed = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.9',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'attacker.example.com',
        ])
        ->getJson('/_test/proxy-check');

    $spoofed->assertOk()->assertJson([
        'ip' => '203.0.113.50',
        'secure' => false,
    ]);
    expect($spoofed->json('host'))->not->toBe('attacker.example.com');

    // Configure an explicit proxy CIDR/IP
    config(['trustedproxy.proxies' => ['10.20.30.40']]);

    // Untrusted direct client STILL cannot spoof even when an upstream proxy is configured
    $untrustedClient = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.9',
            'X-Forwarded-Proto' => 'https',
        ])
        ->getJson('/_test/proxy-check');
    $untrustedClient->assertOk()->assertJson([
        'ip' => '203.0.113.99',
        'secure' => false,
    ]);

    // Request arriving from the configured trusted proxy IS trusted
    $trustedProxy = $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.9',
            'X-Forwarded-Proto' => 'https',
        ])
        ->getJson('/_test/proxy-check');
    $trustedProxy->assertOk()->assertJson([
        'ip' => '198.51.100.9',
        'secure' => true,
    ]);
});

// =========================================================================
// 6. SVG LOGO UPLOAD REJECTION & LEGACY SANDBOX DELIVERY
// =========================================================================

test('Tenant logo upload rejects SVG uploads while legacy SVG logo delivery preserves CSP sandbox headers', function () {
    Storage::fake('public');

    $tenant = p22Tenant('svg-logo');
    $admin = p22User($tenant, 'ADMIN', true);

    $svgFile = UploadedFile::fake()->createWithContent(
        'evil.svg',
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
    );

    $reject = $this->actingAs($admin)->post(route('organization.settings.update'), [
        'name' => $tenant->name,
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QT-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
        'logo' => $svgFile,
    ]);

    $reject->assertSessionHasErrors('logo');
    expect($tenant->fresh()->logo_url)->toBeNull();

    // Valid PNG upload works
    $pngFile = UploadedFile::fake()->image('brand.png', 120, 120);
    $accept = $this->actingAs($admin)->post(route('organization.settings.update'), [
        'name' => $tenant->name,
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QT-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
        'logo' => $pngFile,
    ]);
    $accept->assertSessionHasNoErrors();
    expect($tenant->fresh()->logo_url)->not->toBeNull();

    // Legacy SVG already present in storage continues serving sandboxed CSP
    Storage::disk('public')->put('logos/legacy-brand.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
    $tenant->update(['logo_url' => 'storage/logos/legacy-brand.svg']);

    $serve = $this->get(route('tenants.logo', $tenant->id));
    $serve->assertOk();
    $serve->assertHeader('X-Content-Type-Options', 'nosniff');
    $serve->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
});

// =========================================================================
// 7. SESSION LIFECYCLE, PASSWORD TIMEOUT, & PASSWORD RESET GUARDS
// =========================================================================

test('Session regenerates on login, invalidates on logout, and inactive or inactive-tenant users cannot log in or reset password', function () {
    expect(config('auth.password_timeout'))->toBeLessThanOrEqual(900);

    $activeTenant = p22Tenant('sess-active', true);
    $inactiveTenant = p22Tenant('sess-inactive', false);

    $activeUser = p22User($activeTenant, 'ADMIN', true);
    $inactiveUser = p22User($activeTenant, 'ADMIN', false);
    $inactiveTenantUser = p22User($inactiveTenant, 'ADMIN', true);

    // 1. Session ID regeneration on login + invalidation on logout
    $this->get('/login')->assertOk();
    $preLoginSessionId = session()->getId();

    $this->post('/login', [
        'email' => $activeUser->email,
        'password' => 'password123',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($activeUser);
    expect(session()->getId())->not->toBe($preLoginSessionId);

    $loggedInSessionId = session()->getId();
    $this->post('/logout')->assertRedirect();
    $this->assertGuest();
    expect(session()->getId())->not->toBe($loggedInSessionId);

    // 2. Inactive user & inactive-tenant user rejected on login AND on password reset
    foreach ([$inactiveUser, $inactiveTenantUser] as $blocked) {
        $this->post('/login', [
            'email' => $blocked->email,
            'password' => 'password123',
        ])->assertSessionHasErrors();
        $this->assertGuest();

        $token = Password::broker()->createToken($blocked);

        $resetResp = $this->post('/reset-password', [
            'token' => $token,
            'email' => $blocked->email,
            'password' => 'NewPassword#999',
            'password_confirmation' => 'NewPassword#999',
        ]);

        $resetResp->assertSessionHasErrors('email');
        $this->assertGuest();
        expect(Hash::check('password123', $blocked->fresh()->password))->toBeTrue();
    }
});
