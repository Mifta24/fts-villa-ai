<?php

namespace Tests\Feature;

use App\Http\Controllers\ReservationController;
use App\Http\Controllers\VillaPageController;
use App\Models\Booking;
use App\Models\Conversation;
use App\Models\Villa;
use App\Services\Concierge\ContentGuard;
use App\Services\Reservation\ReservationHandover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ThaiAndTaiwanLocaleTest extends TestCase
{
    use RefreshDatabase;

    private Villa $villa;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.local_llm.base_url' => 'http://llm.test',
            'services.local_llm.api_key' => 'test-key',
            'services.local_llm.model' => 'test-model',
        ]);

        $this->villa = Villa::create([
            'name' => 'Demo', 'slug' => 'demo', 'public_status' => 'published', 'currency' => 'IDR', 'default_locale' => 'id',
            'city' => 'Bogor', 'country' => 'Indonesia', 'check_in_time' => '14:00', 'check_out_time' => '12:00',
        ]);
        $this->villa->unitTypes()->create([
            'name' => 'Garden Villa', 'slug' => 'garden-villa', 'base_price' => 1800000, 'max_adults' => 2, 'max_children' => 1,
            'bed_config' => [['type' => 'king', 'count' => 1]], 'view_type' => 'mountain', 'breakfast_included' => true,
            'is_active' => true, 'sort_order' => 0,
            'translations' => ['th' => ['name' => 'การ์เดนวิลล่า'], 'zh' => ['name' => '花園別墅']],
        ]);
        $this->villa->knowledgeItems()->create([
            'category' => 'facilities', 'title' => 'Pool', 'body' => 'Open daily.', 'is_active' => true,
            'translations' => ['th' => ['title' => 'สระว่ายน้ำ', 'body' => 'เปิดทุกวัน'], 'zh' => ['title' => '游泳池', 'body' => '每日開放']],
        ]);
    }

    public function test_every_page_renders_in_thai_and_taiwan_chinese(): void
    {
        foreach (['/demo', '/demo/units', '/demo/units/garden-villa', '/demo/facilities', '/demo/info', '/demo/staff', '/demo/reservation'] as $path) {
            $this->get("{$path}?lang=th")->assertOk()->assertSee('<html lang="th">', false);
            $this->get("{$path}?lang=zh")->assertOk()->assertSee('<html lang="zh-TW">', false);
        }

        $this->get('/?lang=th')->assertOk()->assertSee('ยินดีต้อนรับสู่')->assertSee('ดูวิลล่า');
        $this->get('/?lang=zh')->assertOk()->assertSee('歡迎來到')->assertSee('探索別墅');
        $this->get('/demo?lang=th')->assertSee('ล็อบบี้เสมือนจริงของคุณ');
        $this->get('/demo?lang=zh')->assertSee('虛擬大廳');
    }

    public function test_admin_translations_are_shown_and_prices_are_identical_in_every_language(): void
    {
        $this->get('/demo/units?lang=th')->assertSee('การ์เดนวิลล่า');
        $this->get('/demo/units?lang=zh')->assertSee('花園別墅');
        $this->get('/demo/facilities?lang=th')->assertSee('สระว่ายน้ำ');
        $this->get('/demo/facilities?lang=zh')->assertSee('游泳池');

        // The villa keeps one currency: the amount must be the same number in all five languages.
        foreach (['id', 'en', 'ja', 'th', 'zh'] as $lang) {
            $this->get("/demo/units/garden-villa?lang={$lang}")->assertOk()->assertSee('1.800.000', false);
        }
    }

    public function test_the_language_switcher_lists_all_five_languages(): void
    {
        $this->get('/demo/units?lang=en')->assertOk()
            ->assertSee('?lang=th', false)->assertSee('?lang=zh', false)
            ->assertSee('ภาษาไทย')->assertSee('繁體中文');
        $this->get('/?lang=en')->assertOk()->assertSee('ภาษาไทย')->assertSee('繁體中文');
    }

    public function test_th_and_zh_stage_copy_mirrors_the_english_keys_and_placeholders(): void
    {
        $reflection = new \ReflectionClass(VillaPageController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $call = fn (string $method, string $locale) => (function () use ($method, $locale) {
            return $this->$method($locale);
        })->call($controller);

        $narration = $reflection->getConstant('NARRATION')['en'];
        $terms = $reflection->getConstant('UNIT_TERMS')['en'];

        foreach (['th', 'zh'] as $locale) {
            $copy = require app_path("Support/StageLang/{$locale}.php");

            $this->assertEqualsCanonicalizing(array_keys($narration), array_keys($copy['narration']), "{$locale} narration");
            $this->assertEqualsCanonicalizing(array_keys($terms['bed']), array_keys($copy['unit_terms']['bed']));
            $this->assertEqualsCanonicalizing(array_keys($terms['view']), array_keys($copy['unit_terms']['view']));
            $this->assertEqualsCanonicalizing(array_keys($terms['amenity']), array_keys($copy['unit_terms']['amenity']));

            foreach (['lobbyLabels' => 'lobby', 'labels' => 'labels', 'openingLabels' => 'opening'] as $method => $group) {
                $this->assertEqualsCanonicalizing(array_keys($call($method, 'en')), array_keys($copy[$group]), "{$locale} {$group}");
            }

            $this->assertEqualsCanonicalizing(array_keys(ReservationController::MESSAGES['en']), array_keys(ReservationController::MESSAGES[$locale]), "{$locale} messages");
            $this->assertEqualsCanonicalizing(array_keys($call('wizardLabels', 'en')), array_keys($call('wizardLabels', $locale)), "{$locale} wizard");

            // placeholders (:name, :count ...) must survive translation
            foreach ($narration as $key => $text) {
                preg_match_all('/:[a-z]+/', $text, $en);
                preg_match_all('/:[a-z]+/', $copy['narration'][$key], $other);
                $this->assertEqualsCanonicalizing($en[0], $other[0], "{$locale} narration.{$key} placeholders");
            }
        }
    }

    public function test_the_ai_replies_in_the_language_the_guest_writes_in(): void
    {
        $guard = new ContentGuard;

        $this->assertSame('th', $guard->detectLocale('มีสระว่ายน้ำไหมคะ', 'en'));
        $this->assertSame('zh', $guard->detectLocale('請問有游泳池嗎', 'en'));
        $this->assertSame('zh', $guard->detectLocale('請問有哪些選擇？請告訴我名稱。', 'en'), 'Taiwanese text ending in 。 is not Japanese.');
        $this->assertSame('ja', $guard->detectLocale('部屋はありますか。', 'en'));
        $this->assertSame('ja', $guard->detectLocale('プールはありますか', 'en'));
        $this->assertStringContainsString('ขออภัย', $guard->refusal('th'));
        $this->assertStringContainsString('很抱歉', $guard->refusal('zh'));
    }

    public function test_conversations_start_in_thai_and_taiwan_chinese_and_the_prompt_names_the_language(): void
    {
        $this->postJson('/demo/concierge/start', ['locale' => 'th'])->assertOk()->assertJsonPath('locale', 'th');
        $token = $this->postJson('/demo/concierge/start', ['locale' => 'zh'])->assertOk()->assertJsonPath('locale', 'zh')->json('guest_token');

        Http::fake(['llm.test/*' => Http::response(['choices' => [['message' => ['content' => '您好'], 'finish_reason' => 'stop']]])]);

        $this->postJson('/demo/concierge/message', ['guest_token' => $token, 'message' => '你好'])->assertOk();

        Http::assertSent(function ($request) {
            $system = $request['messages'][0]['content'];
            $messages = $request['messages'];
            $last = $messages[array_key_last($messages)]['content'];

            return str_contains($system, 'Traditional Chinese for Taiwan') && str_contains($last, 'Traditional Chinese for Taiwan (繁體中文)');
        });
    }

    public function test_the_handover_and_error_messages_follow_the_language(): void
    {
        $token = $this->postJson('/demo/concierge/start', ['locale' => 'th'])->json('guest_token');
        Conversation::where('guest_token', $token)->update(['status' => Conversation::STATUS_HANDED_OVER]);

        $this->postJson('/demo/concierge/message', ['guest_token' => $token, 'message' => 'สวัสดี'])
            ->assertOk()
            ->assertJsonPath('message.content', __('concierge.handed_over', [], 'th'));

        $this->assertStringContainsString('ทีมงานวิลล่า', __('concierge.handed_over', [], 'th'));
        $this->assertStringContainsString('別墅團隊', __('concierge.handed_over', [], 'zh'));
        $this->assertSame('This conversation no longer exists. Please start a new one.', __('concierge.conversation_missing', [], 'en'));
    }

    public function test_reservation_validation_messages_are_thai_and_taiwan_chinese(): void
    {
        $payload = ['check_in' => '2020-01-01', 'check_out' => '2020-01-03', 'adults' => 2, 'children' => 0, 'units' => 1, 'unit_type_slug' => 'garden-villa'];

        $this->postJson('/demo/reservation/quote', [...$payload, 'locale' => 'th'])
            ->assertStatus(422)->assertJsonPath('errors.check_in.0', 'วันเช็คอินต้องไม่เป็นวันที่ผ่านมาแล้ว');
        $this->postJson('/demo/reservation/quote', [...$payload, 'locale' => 'zh'])
            ->assertStatus(422)->assertJsonPath('errors.check_in.0', '入住日期不可早於今天。');
    }

    public function test_staff_hand_over_links_are_localised(): void
    {
        $this->villa->update(['whatsapp' => '6281234567890', 'email' => 'hi@demo.test']);
        $handover = app(ReservationHandover::class);

        $this->assertStringContainsString(rawurlencode('您好，我想與別墅團隊聯繫。'), $handover->forStaff($this->villa, 'zh')['whatsapp_url']);
        $this->assertStringContainsString(rawurlencode('สวัสดีค่ะ ดิฉันต้องการพูดคุยกับทีมงานวิลล่า'), $handover->forStaff($this->villa, 'th')['whatsapp_url']);

        $unit = $this->villa->unitTypes()->first();
        $booking = new Booking([
            'guest_name' => 'Ann', 'check_in' => '2027-03-05', 'check_out' => '2027-03-07', 'adults' => 2, 'children' => 0,
            'unit_count' => 1, 'reference' => 'VLA-1', 'notes' => null,
        ]);
        $booking->setRelation('unitType', $unit);

        $this->assertStringContainsString(rawurlencode('入住: 2027年3月5日'), $handover->forBooking($this->villa, $booking, 'zh')['whatsapp_url']);
    }
}
