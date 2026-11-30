<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\UnitType;
use App\Models\Villa;
use App\Services\Reservation\ReservationHandover;
use App\Services\Reservation\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReservationController extends Controller
{
    private const SUPPORTED_LOCALES = ['id', 'en', 'ja', 'th', 'zh'];

    private const PHONE_PATTERN = '/^\+?[0-9\s\-().]{6,20}$/';

    /**
     * Guest-facing validation messages, keyed by locale.
     *
     * @var array<string, array<string, string>>
     */
    public const MESSAGES = [
        'en' => [
            'invalid' => 'Please check this field.',
            'check_in_past' => 'Check-in cannot be in the past.',
            'check_out_after' => 'Check-out must be after check-in.',
            'too_long' => 'Stays are limited to :max nights. Please contact villa staff for longer stays.',
            'unit_unknown' => 'Please choose a villa.',
            'capacity' => 'This villa does not fit that many guests. Choose another villa or add villas.',
            'unavailable' => 'This villa is not available for those dates.',
            'contact_email' => 'Please enter a valid email address.',
            'contact_phone' => 'Please enter a valid phone or WhatsApp number.',
        ],
        'id' => [
            'invalid' => 'Mohon periksa kolom ini.',
            'check_in_past' => 'Tanggal check-in tidak boleh di masa lalu.',
            'check_out_after' => 'Tanggal check-out harus setelah check-in.',
            'too_long' => 'Lama menginap dibatasi :max malam. Hubungi staf villa untuk menginap lebih lama.',
            'unit_unknown' => 'Silakan pilih villa.',
            'capacity' => 'Villa ini tidak cukup untuk jumlah tamu tersebut. Pilih villa lain atau tambah villa.',
            'unavailable' => 'Villa ini tidak tersedia pada tanggal tersebut.',
            'contact_email' => 'Masukkan alamat email yang valid.',
            'contact_phone' => 'Masukkan nomor telepon atau WhatsApp yang valid.',
        ],
        'ja' => [
            'invalid' => 'この項目をご確認ください。',
            'check_in_past' => 'チェックイン日は過去にできません。',
            'check_out_after' => 'チェックアウト日はチェックインより後にしてください。',
            'too_long' => 'ご宿泊は最大:max泊までです。それ以上はスタッフにご相談ください。',
            'unit_unknown' => 'ヴィラを選択してください。',
            'capacity' => 'このヴィラでは人数に対応できません。別のヴィラを選ぶか、ヴィラ数を増やしてください。',
            'unavailable' => 'この日程では、このヴィラはご利用いただけません。',
            'contact_email' => '有効なメールアドレスを入力してください。',
            'contact_phone' => '有効な電話番号またはWhatsApp番号を入力してください。',
        ],
        'th' => [
            'invalid' => 'โปรดตรวจสอบข้อมูลในช่องนี้',
            'check_in_past' => 'วันเช็คอินต้องไม่เป็นวันที่ผ่านมาแล้ว',
            'check_out_after' => 'วันเช็คเอาต์ต้องอยู่หลังวันเช็คอิน',
            'too_long' => 'เข้าพักได้สูงสุด :max คืน หากต้องการพักนานกว่านี้ โปรดติดต่อทีมงานวิลล่า',
            'unit_unknown' => 'โปรดเลือกวิลล่า',
            'capacity' => 'วิลล่านี้รองรับจำนวนแขกดังกล่าวไม่ได้ โปรดเลือกวิลล่าอื่นหรือเพิ่มจำนวนวิลล่า',
            'unavailable' => 'วิลล่านี้ไม่ว่างในวันที่ดังกล่าว',
            'contact_email' => 'โปรดกรอกที่อยู่อีเมลที่ถูกต้อง',
            'contact_phone' => 'โปรดกรอกหมายเลขโทรศัพท์หรือ WhatsApp ที่ถูกต้อง',
        ],
        'zh' => [
            'invalid' => '請檢查此欄位。',
            'check_in_past' => '入住日期不可早於今天。',
            'check_out_after' => '退房日期必須晚於入住日期。',
            'too_long' => '住宿天數上限為 :max 晚。如需長期住宿，請聯繫別墅團隊。',
            'unit_unknown' => '請選擇別墅房型。',
            'capacity' => '此別墅無法容納這麼多賓客。請選擇其他別墅，或增加別墅間數。',
            'unavailable' => '此別墅在該日期無法預訂。',
            'contact_email' => '請輸入有效的電子郵件地址。',
            'contact_phone' => '請輸入有效的電話或 WhatsApp 號碼。',
        ],
    ];

    public function __construct(
        private readonly ReservationService $reservations,
        private readonly ReservationHandover $handover,
    ) {}

    public function quote(Request $request, string $villaSlug): JsonResponse
    {
        $villa = $this->publishedVilla($villaSlug);
        $locale = $this->locale($request, $villa);

        $data = $request->validate($this->stayRules($villa), $this->validationMessages($locale));
        [$unitType, $checkIn, $checkOut, $units, $extraBed] = $this->resolveStay($villa, $data, $locale);

        $quote = $this->reservations->quote($unitType, $checkIn, $checkOut, $units, $extraBed);

        if (! $quote) {
            return $this->unavailable($villa, $unitType, $data, $locale);
        }

        return response()->json([
            'available' => true,
            'nights' => $quote['nights'],
            'unit_total' => $quote['unit_total'],
            'extra_bed_total' => $quote['extra_bed_total'],
            'grand_total' => $quote['grand_total'],
            'currency' => $villa->currency,
        ]);
    }

    public function store(Request $request, string $villaSlug): JsonResponse
    {
        $villa = $this->publishedVilla($villaSlug);
        $locale = $this->locale($request, $villa);
        $messages = self::MESSAGES[$locale];

        $data = $request->validate([
            ...$this->stayRules($villa),
            'guest_name' => ['required', 'string', 'max:100'],
            'contact_type' => ['required', Rule::in(['whatsapp', 'phone', 'email'])],
            'contact_value' => ['required', 'string', 'max:120'],
            'special_request' => ['nullable', 'string', 'max:500'],
            'guest_token' => ['nullable', 'uuid'],
        ], $this->validationMessages($locale));

        $isEmail = $data['contact_type'] === 'email';

        if ($isEmail && ! filter_var($data['contact_value'], FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['contact_value' => $messages['contact_email']]);
        }

        if (! $isEmail && ! preg_match(self::PHONE_PATTERN, $data['contact_value'])) {
            throw ValidationException::withMessages(['contact_value' => $messages['contact_phone']]);
        }

        [$unitType, $checkIn, $checkOut, $units, $extraBed] = $this->resolveStay($villa, $data, $locale);

        $conversation = isset($data['guest_token'])
            ? Conversation::where('villa_id', $villa->id)->where('guest_token', $data['guest_token'])->first()
            : null;

        $booking = $this->reservations->createRequest($villa, $unitType, [
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'adults' => (int) $data['adults'],
            'children' => (int) ($data['children'] ?? 0),
            'units' => $units,
            'extra_bed' => $extraBed,
            'guest_name' => $data['guest_name'],
            'guest_email' => $isEmail ? $data['contact_value'] : null,
            'guest_phone' => $isEmail ? null : $data['contact_value'],
            'contact_type' => $data['contact_type'],
            'notes' => $data['special_request'] ?? null,
        ], $conversation);

        if (! $booking) {
            return $this->unavailable($villa, $unitType, $data, $locale);
        }

        return response()->json([
            'reference' => $booking->reference,
            'status' => $booking->status,
            'total' => (float) $booking->total_price,
            'currency' => $villa->currency,
            'handover' => $this->handover->forBooking($villa, $booking, $locale),
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function stayRules(Villa $villa): array
    {
        $today = now($villa->timezone)->toDateString();

        return [
            'unit_type_slug' => ['required', 'string', 'max:120'],
            'check_in' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:10'],
            'units' => ['required', 'integer', 'min:1', 'max:10'],
            'extra_bed' => ['nullable', 'boolean'],
            'locale' => ['nullable', Rule::in(self::SUPPORTED_LOCALES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validationMessages(string $locale): array
    {
        $messages = self::MESSAGES[$locale];

        return [
            'required' => $messages['invalid'],
            'date_format' => $messages['invalid'],
            'integer' => $messages['invalid'],
            'min' => $messages['invalid'],
            'max' => $messages['invalid'],
            'boolean' => $messages['invalid'],
            'in' => $messages['invalid'],
            'uuid' => $messages['invalid'],
            'after_or_equal' => $messages['check_in_past'],
            'after' => $messages['check_out_after'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: UnitType, 1: CarbonImmutable, 2: CarbonImmutable, 3: int, 4: bool}
     */
    private function resolveStay(Villa $villa, array $data, string $locale): array
    {
        $messages = self::MESSAGES[$locale];

        $unitType = $villa->unitTypes()->where('is_active', true)->where('slug', $data['unit_type_slug'])->first();

        if (! $unitType) {
            throw ValidationException::withMessages(['unit_type_slug' => $messages['unit_unknown']]);
        }

        $checkIn = CarbonImmutable::parse($data['check_in'])->startOfDay();
        $checkOut = CarbonImmutable::parse($data['check_out'])->startOfDay();

        if ($checkIn->diffInDays($checkOut) > ReservationService::MAX_NIGHTS) {
            throw ValidationException::withMessages([
                'check_out' => str_replace(':max', (string) ReservationService::MAX_NIGHTS, $messages['too_long']),
            ]);
        }

        $units = (int) $data['units'];

        if (! $this->reservations->fitsOccupancy($unitType, (int) $data['adults'], (int) ($data['children'] ?? 0), $units)) {
            throw ValidationException::withMessages(['adults' => $messages['capacity']]);
        }

        return [$unitType, $checkIn, $checkOut, $units, (bool) ($data['extra_bed'] ?? false)];
    }

    /**
     * The unit cannot be booked for those nights: say so, and offer the unit
     * types that can host the same party on the same dates.
     *
     * @param  array<string, mixed>  $data
     */
    private function unavailable(Villa $villa, UnitType $requested, array $data, string $locale): JsonResponse
    {
        $checkIn = CarbonImmutable::parse($data['check_in'])->startOfDay();
        $checkOut = CarbonImmutable::parse($data['check_out'])->startOfDay();
        $units = (int) $data['units'];
        $adults = (int) $data['adults'];
        $children = (int) ($data['children'] ?? 0);

        $alternatives = $villa->unitTypes()
            ->where('is_active', true)
            ->whereKeyNot($requested->id)
            ->orderBy('sort_order')
            ->get()
            ->filter(fn (UnitType $unitType) => $this->reservations->fitsOccupancy($unitType, $adults, $children, $units))
            ->map(function (UnitType $unitType) use ($checkIn, $checkOut, $units, $locale) {
                $quote = $this->reservations->quote($unitType, $checkIn, $checkOut, $units);

                return $quote ? [
                    'slug' => $unitType->slug,
                    'name' => $unitType->translatedName($locale),
                    'total' => $quote['grand_total'],
                ] : null;
            })
            ->filter()
            ->values();

        $message = self::MESSAGES[$locale]['unavailable'];

        return response()->json([
            'message' => $message,
            'errors' => ['unit_type_slug' => [$message]],
            'alternatives' => $alternatives,
            'currency' => $villa->currency,
        ], 422);
    }

    private function locale(Request $request, Villa $villa): string
    {
        return in_array($request->input('locale'), self::SUPPORTED_LOCALES, true)
            ? $request->input('locale')
            : $villa->default_locale;
    }

    private function publishedVilla(string $villaSlug): Villa
    {
        $villa = Villa::where('slug', $villaSlug)->first();

        abort_if(! $villa || ! $villa->isPublished(), 404);

        return $villa;
    }
}
