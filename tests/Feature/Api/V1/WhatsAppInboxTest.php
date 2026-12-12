<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppSender;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Admin → WhatsApp → Inbox: what people write to Listee's number is kept,
 * shown next to what Listee sent them, and admin can reply inside 24 hours.
 * Admin → Businesses can send the vendor welcome.
 */
class WhatsAppInboxTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'meta-app-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-12 11:00:00', 'Asia/Kolkata')->utc());
        Http::preventStrayRequests();
        app(WhatsAppSettings::class)->update([
            'enabled' => true,
            'autoMessages' => false,
            'token' => 'meta-token',
            'appSecret' => self::SECRET,
            'phoneNumberId' => '1383430401525653',
            'wabaId' => '1080452131420166',
            'appId' => '1660845965369167',
        ]);
        app(WhatsAppWalletService::class)->add(500, 'topup', null, null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): static
    {
        return $this->withToken(User::factory()->admin()->create()->createToken('api')->plainTextToken);
    }

    private function webhook(array $value, string $field = 'messages'): TestResponse
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => $field, 'value' => $value]]]]]);

        return $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, self::SECRET),
        ], $raw);
    }

    private function incoming(string $text, string $from = '919876543210', string $id = 'wamid.in1'): TestResponse
    {
        return $this->webhook([
            'messaging_product' => 'whatsapp',
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ramesh']]],
            'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]],
        ]);
    }

    public function test_a_message_someone_sends_lands_in_the_inbox_once(): void
    {
        $this->incoming('Mera order kab aayega?')->assertOk();
        $this->incoming('Mera order kab aayega?')->assertOk(); // Meta retries: no duplicate

        $this->assertSame(1, DB::table('whatsapp_inbox')->count());
        $row = DB::table('whatsapp_inbox')->first();
        $this->assertSame('9876543210', $row->phone);
        $this->assertSame('Mera order kab aayega?', $row->body);
        $this->assertNull($row->read_at);
    }

    public function test_photos_keep_their_caption_and_file_id(): void
    {
        $this->webhook([
            'contacts' => [['wa_id' => '919876543210', 'profile' => ['name' => 'Ramesh']]],
            'messages' => [['from' => '919876543210', 'id' => 'wamid.img', 'timestamp' => (string) now()->timestamp, 'type' => 'image',
                'image' => ['id' => 'media-77', 'mime_type' => 'image/jpeg', 'caption' => 'Menu photo']]],
        ])->assertOk();

        $row = DB::table('whatsapp_inbox')->first();
        $this->assertSame('image', $row->type);
        $this->assertSame('Menu photo', $row->body);
        $this->assertSame('media-77', $row->media_id);
    }

    public function test_conversations_list_both_sides_and_opening_marks_read(): void
    {
        $owner = User::factory()->create(['phone' => '9876543210', 'name' => 'Ramesh Gupta']);
        Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Gupta Sweets']);
        WhatsAppMessage::create(['purpose' => 'vendor_welcome', 'phone' => '9876543210', 'status' => 'delivered', 'body' => 'Hello Ramesh, welcome to Listee!']);
        Carbon::setTestNow(now()->addMinute());
        $this->incoming('Thank you');

        $list = $this->admin()->getJson('/api/v1/admin/whatsapp/inbox')->assertOk()->json('data');
        $this->assertSame(1, $list['total']);
        $this->assertSame(1, $list['unreadTotal']);
        $c = $list['conversations'][0];
        $this->assertSame('9876543210', $c['phone']);
        $this->assertSame('Ramesh Gupta', $c['who']['name']);
        $this->assertSame('Gupta Sweets', $c['who']['shop']);
        $this->assertSame('Thank you', $c['last']['text']);
        $this->assertTrue($c['windowOpen']);

        $thread = $this->getJson('/api/v1/admin/whatsapp/inbox/9876543210')->assertOk()->json('data');
        $this->assertSame(['out', 'in'], array_column($thread['items'], 'direction'));
        $this->assertSame('Hello Ramesh, welcome to Listee!', $thread['items'][0]['body']);
        $this->assertSame(0, $thread['unreadTotal']);

        $this->getJson('/api/v1/admin/whatsapp/inbox?search=gupta')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/admin/whatsapp/inbox?search=nobody')->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_admin_replies_free_inside_24_hours_only(): void
    {
        Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.reply1']]])]);
        $this->incoming('Hi');

        $this->admin()->postJson('/api/v1/admin/whatsapp/inbox/9876543210/reply', ['text' => 'Namaste! Kaise madad karein?'])->assertOk();
        $sent = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages'))->first()[0]->data();
        $this->assertSame('text', $sent['type']);
        $this->assertSame('919876543210', $sent['to']);
        $reply = WhatsAppMessage::where('purpose', 'reply')->first();
        $this->assertSame('sent', $reply->status);
        $this->assertSame(0.0, (float) $reply->cost);

        Carbon::setTestNow(now()->addHours(25));
        $this->postJson('/api/v1/admin/whatsapp/inbox/9876543210/reply', ['text' => 'Late'])->assertStatus(422);
        $this->assertSame(1, WhatsAppMessage::where('purpose', 'reply')->count());
    }

    public function test_a_failed_status_says_why_in_plain_words(): void
    {
        $m = WhatsAppMessage::create(['purpose' => 'test', 'phone' => '9876543210', 'status' => 'sent', 'wamid' => 'wamid.x1', 'cost' => 0.17]);

        $this->webhook(['statuses' => [['id' => 'wamid.x1', 'status' => 'failed', 'recipient_id' => '919876543210',
            'errors' => [['code' => 131042, 'title' => 'Business eligibility payment issue']]]]])->assertOk();

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertStringStartsWith('(131042) Meta could not charge', $m->error);
        $this->assertSame(0.0, (float) $m->cost);
    }

    public function test_sent_templates_keep_the_text_the_person_saw(): void
    {
        Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.t1']]])]);
        $template = WhatsAppTemplate::create([
            'name' => 'listee_order_accepted', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'body' => 'Hi {{1}}, {{2}} accepted your order.',
            'variables' => ['header' => null, 'body' => [['source' => 'customer_name'], ['source' => 'shop_name']], 'buttons' => []],
        ]);

        $m = app(WhatsAppSender::class)->send($template, '9876543210', 'order_accepted', ['customer_name' => 'Priya', 'shop_name' => 'Sharma Sweets']);

        $this->assertSame('Hi Priya, Sharma Sweets accepted your order.', $m->fresh()->body);
    }

    public function test_admin_sends_the_vendor_welcome_from_businesses(): void
    {
        Http::fake(['graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(8)]]])]);
        WhatsAppTemplate::create([
            'name' => 'listee_vendor_welcome', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'APPROVED',
            'body' => 'Hello {{1}}, welcome to Listee! Your shop {{2}} is now registered with us. App: {{3}}',
            'variables' => ['header' => null, 'body' => [['source' => 'custom'], ['source' => 'custom'], ['source' => 'custom']], 'buttons' => []],
        ]);
        $owner = User::factory()->create(['phone' => '9876543210', 'name' => 'Ramesh']);
        $shop = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Gupta Sweets']);

        $this->admin()->postJson("/api/v1/admin/businesses/{$shop->uuid}/welcome")->assertOk();
        $this->postJson("/api/v1/admin/businesses/{$shop->uuid}/welcome")->assertOk(); // same day: not sent twice

        $this->assertSame(1, WhatsAppMessage::where('purpose', 'vendor_welcome')->count());
        $this->assertStringContainsString('Hello Ramesh, welcome to Listee! Your shop Gupta Sweets', (string) WhatsAppMessage::first()->body);
    }
}
