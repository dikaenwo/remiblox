<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\StoreSetting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RemiBloxApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_public_bootstrap_has_zero_dummy_orders_or_reviews(): void
    {
        $res = $this->getJson('/api/store/bootstrap');

        $res->assertOk()
            ->assertJsonPath('storeConfig.storeOpen', true)
            ->assertJsonPath('paymentGateway.provider', 'sumopod')
            ->assertJsonCount(16, 'storeConfig.loginPackages')
            ->assertJsonCount(3, 'storeConfig.promoCodes')
            ->assertJsonCount(0, 'reviews')
            ->assertJsonCount(0, 'topBuyers')
            ->assertJsonPath('stats.completedOrders', 0)
            ->assertJsonPath('stats.totalRobuxSold', 0);

        $this->getJson('/api/orders/track')
            ->assertOk()
            ->assertJsonCount(0, 'orders');
    }

    public function test_order_creation_requires_real_contact_encrypts_login_and_admin_fulfillment_deducts_stock_once(): void
    {
        config(['services.sumopod.api_key' => '']);

        $res = $this->postJson('/api/orders', [
            'mode' => 'login',
            'username' => 'builderman',
            'displayName' => 'builderman',
            'robloxUserId' => 156,
            'buyerEmail' => 'buyer@remiblox.store',
            'buyerPhone' => '081234567890',
            'packageId' => 'lgn-1000',
            'password' => 'SuperSecretRobloxPass!',
            'backupCode' => '8K4M-9X2P',
            'paymentTab' => 'qris',
            'promoCode' => 'REMIGOLD',
        ]);

        $res->assertCreated()
            ->assertJsonPath('order.mode', 'login')
            ->assertJsonPath('order.robux', 1000)
            ->assertJsonPath('order.subtotal', 154000)
            ->assertJsonPath('order.discount', 2500)
            ->assertJsonPath('order.promoUsed', 'REMIGOLD')
            ->assertJsonMissingPath('order.password')
            ->assertJsonMissingPath('order.encrypted_login_password')
            ->assertJsonMissingPath('order.encrypted_backup_code');

        $orderCode = $res->json('order.id');
        $dbOrder = Order::query()->where('order_code', $orderCode)->firstOrFail();

        $this->assertNotEquals('SuperSecretRobloxPass!', $dbOrder->encrypted_login_password);
        $this->assertEquals('SuperSecretRobloxPass!', Crypt::decryptString($dbOrder->encrypted_login_password));
        $this->assertEquals('8K4M-9X2P', Crypt::decryptString($dbOrder->encrypted_backup_code));

        $this->postJson('/api/reviews', [
            'orderCode' => $orderCode,
            'rating' => 5,
            'comment' => 'Belum selesai coba kirim ulasan.',
        ])->assertStatus(422);

        $login = $this->postJson('/api/admin/login', [
            'email' => 'admin@remiblox.id',
            'password' => 'RemiAdmin123!',
        ]);
        $token = $login->json('token');

        $stockBefore = StoreSetting::current()->robux_stock;
        $this->withToken($token)
            ->patchJson("/api/admin/orders/{$orderCode}/status", ['status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('order.status', 'delivered');

        $this->assertEquals($stockBefore - 1000, StoreSetting::current()->robux_stock);

        $this->withToken($token)
            ->patchJson("/api/admin/orders/{$orderCode}/status", ['status' => 'delivered'])
            ->assertOk();
        $this->assertEquals($stockBefore - 1000, StoreSetting::current()->robux_stock);

        $this->postJson('/api/reviews', [
            'orderCode' => $orderCode,
            'rating' => 5,
            'comment' => 'Proses cepat dan foto avatar sesuai akun Roblox!',
        ])->assertCreated();

        $this->getJson('/api/store/bootstrap')
            ->assertOk()
            ->assertJsonPath('stats.completedOrders', 1)
            ->assertJsonPath('stats.totalRobuxSold', 1000)
            ->assertJsonCount(1, 'topBuyers')
            ->assertJsonCount(1, 'reviews');
    }

    public function test_admin_endpoints_reject_unauthenticated_and_non_admin_users(): void
    {
        $this->getJson('/api/admin/dashboard')->assertUnauthorized();
        $this->getJson('/api/admin/robux-worker/status')->assertUnauthorized();

        $member = User::query()->create([
            'name' => 'Regular Member',
            'email' => 'member@remiblox.id',
            'password' => Hash::make('MemberPass123!'),
            'role' => 'member',
        ]);
        $memberToken = $member->createToken('test')->plainTextToken;

        $this->withToken($memberToken)
            ->getJson('/api/admin/dashboard')
            ->assertForbidden();

        $this->withToken($memberToken)
            ->getJson('/api/admin/robux-worker/status')
            ->assertForbidden();
    }

    public function test_admin_sanctum_login_and_crud_operations(): void
    {
        $login = $this->postJson('/api/admin/login', [
            'email' => 'admin@remiblox.id',
            'password' => 'RemiAdmin123!',
        ]);
        $login->assertOk()->assertJsonStructure(['token', 'admin' => ['name', 'email']]);
        $token = $login->json('token');

        $this->withToken($token)
            ->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonStructure(['metrics', 'weeklyChart', 'orders', 'storeConfig', 'sumopodConfig']);

        $this->withToken($token)
            ->putJson('/api/admin/settings', [
                'storeOpen' => true,
                'robuxStock' => 888000,
                'usernameRatePer100' => 14700,
            ])
            ->assertOk()
            ->assertJsonPath('storeConfig.usernameRatePer100', 14700)
            ->assertJsonPath('storeConfig.robuxStock', 888000);

        $this->withToken($token)
            ->putJson('/api/admin/sumopod-webhook', [
                'webhookToken' => 'whtok_test_token_123',
                'webhookSecret' => 'whsec_dGVzdF9zZWNyZXRfa2V5XzEyMw==',
            ])
            ->assertOk()
            ->assertJsonPath('sumopodConfig.webhookTokenConfigured', true)
            ->assertJsonPath('sumopodConfig.webhookSecretConfigured', true);

        $this->withToken($token)
            ->postJson('/api/admin/promos', [
                'code' => 'VIPGOLD10',
                'type' => 'percent',
                'value' => 10,
                'minSpend' => 20000,
                'label' => 'Diskon 10% VIP Gold!',
            ])
            ->assertCreated();

        $this->withToken($token)
            ->deleteJson('/api/admin/promos/VIPGOLD10')
            ->assertOk();
    }

    public function test_sumopod_payment_webhook_triggers_robux_worker_and_hmac_callback_delivers_order(): void
    {
        $svixSecretRaw = 'remiblox_svix_secret_32bytes_key';
        $svixSecret = 'whsec_'.base64_encode($svixSecretRaw);
        $workerSecret = 'remiblox_worker_hmac_test_secret_64';

        config([
            'services.sumopod.env' => 'production',
            'services.sumopod.api_key' => 'sumopod-live-key-test',
            'services.sumopod.webhook_token' => 'whtok_remiblox_test',
            'services.sumopod.webhook_secret' => $svixSecret,
            'services.sumopod.return_url' => 'https://remiblox.store',
            'services.robux_worker.host' => '127.0.0.1',
            'services.robux_worker.port' => 3003,
            'services.robux_worker.secret' => $workerSecret,
            'services.robux_worker.callback_url' => 'https://remiblox.store/api/webhooks/robux-worker',
        ]);

        Http::fake([
            'https://api-pay.sumopod.com/api/v1/payments' => Http::response([
                'payment_id' => 'sp-pay-0001',
                'order_id' => 'RMBX-TEST',
                'amount' => 68273,
                'fee' => 778,
                'net_amount' => 67495,
                'currency' => 'IDR',
                'payment_link_url' => 'https://checkout.pymnt.app/payment-links/sp-link-0001',
                'status' => 'pending',
                'expires_at' => now()->addHours(24)->toISOString(),
            ], 201),
            'http://127.0.0.1:3003/api/robux/send' => Http::response([
                'ok' => true,
                'id' => 'job_rmbx_001',
                'status' => 'queued',
            ], 202),
            'http://127.0.0.1:3003/api/jobs/job_rmbx_001/proof' => Http::response(
                str_repeat("\x89PNG\r\n\x1a\n", 30),
                200,
                ['Content-Type' => 'image/png']
            ),
        ]);

        // 1. Create Via Username order -> calls SumoPod POST /api/v1/payments
        $create = $this->postJson('/api/orders', [
            'mode' => 'username',
            'username' => 'builderman',
            'displayName' => 'builderman',
            'robloxUserId' => 156,
            'buyerEmail' => 'buyer@remiblox.store',
            'buyerPhone' => '081234567890',
            'robux' => 500,
            'ageCategory' => '18+',
            'paymentTab' => 'qris',
        ]);

        $create->assertCreated()
            ->assertJsonPath('gatewayConfigured', true)
            ->assertJsonPath('gatewayEnv', 'production')
            ->assertJsonPath('order.payment.provider', 'sumopod')
            ->assertJsonPath('order.payment.paymentId', 'sp-pay-0001')
            ->assertJsonPath('order.payment.paymentUrl', 'https://checkout.pymnt.app/payment-links/sp-link-0001');

        $orderCode = $create->json('order.id');
        $total = (int) $create->json('order.total');

        // 2. Spoofed SumoPod webhook must be rejected (403)
        $this->postJson('/api/payments/sumopod/webhook', [
            'event' => 'payment.completed',
            'data' => [
                'payment_id' => 'sp-pay-0001',
                'order_id' => $orderCode,
                'amount' => $total,
                'status' => 'completed',
            ],
        ], ['X-Webhook-Token' => 'wrong-token'])->assertForbidden();

        // 3. Valid Svix-signed SumoPod payment.completed webhook transitions order to processing AND dispatches Robux Worker!
        $webhookPayload = json_encode([
            'event' => 'payment.completed',
            'data' => [
                'payment_id' => 'sp-pay-0001',
                'order_id' => $orderCode,
                'amount' => $total,
                'fee' => 778,
                'net_amount' => $total - 778,
                'status' => 'completed',
            ],
        ]);
        $svixId = 'msg_test_001';
        $svixTs = (string) time();
        $svixSig = 'v1,'.base64_encode(hash_hmac('sha256', "{$svixId}.{$svixTs}.{$webhookPayload}", $svixSecretRaw, true));

        $this->call(
            'POST',
            '/api/payments/sumopod/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_SVIX_ID' => $svixId,
                'HTTP_SVIX_TIMESTAMP' => $svixTs,
                'HTTP_SVIX_SIGNATURE' => $svixSig,
            ],
            $webhookPayload
        )->assertOk()->assertJsonPath('status', 'processing');

        $dbOrder = Order::query()->where('order_code', $orderCode)->firstOrFail();
        $this->assertEquals('processing', $dbOrder->status);
        $this->assertEquals('job_rmbx_001', $dbOrder->robux_job_id);
        $this->assertEquals('queued', $dbOrder->robux_status);

        // 4. Forged Robux Worker callback must be rejected (403)
        $workerPayload = json_encode([
            'id' => 'job_rmbx_001',
            'inv' => $orderCode,
            'status' => 'sent',
            'amount' => 500,
            'proof_file' => 'job_rmbx_001.png',
        ]);

        $this->call(
            'POST',
            '/api/webhooks/robux-worker',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_WORKER_SIGNATURE' => 'forged-hmac',
            ],
            $workerPayload
        )->assertForbidden();

        // 5. Valid HMAC-signed Robux Worker callback marks order delivered & deducts stock!
        $stockBefore = StoreSetting::current()->robux_stock;
        $validWorkerSig = hash_hmac('sha256', $workerPayload, $workerSecret);

        $this->call(
            'POST',
            '/api/webhooks/robux-worker',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_WORKER_SIGNATURE' => $validWorkerSig,
            ],
            $workerPayload
        )->assertOk()->assertJsonPath('status', 'delivered');

        $this->assertEquals($stockBefore - 500, StoreSetting::current()->robux_stock);

        // 6. Status endpoint reflects delivered + proof URL
        $this->getJson("/api/orders/{$orderCode}/payment-status")
            ->assertOk()
            ->assertJsonPath('paid', true)
            ->assertJsonPath('order.status', 'delivered')
            ->assertJsonPath('order.robuxWorker.status', 'sent');
    }
}
