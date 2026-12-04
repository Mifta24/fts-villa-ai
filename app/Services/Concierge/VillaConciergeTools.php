<?php

namespace App\Services\Concierge;

use App\Models\Conversation;
use App\Models\HandoverRequest;
use App\Models\UnitType;
use App\Models\Villa;
use App\Models\VillaKnowledgeItem;
use App\Services\Reservation\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Executes the AI Concierge's tools against this villa's controlled data.
 * Every villa fact, unit, price and availability answer must pass through
 * here — the model itself is never trusted to hold any of it.
 */
class VillaConciergeTools
{
    public function __construct(
        private readonly Villa $villa,
        private readonly Conversation $conversation,
        private readonly string $locale,
        private readonly ReservationService $reservations = new ReservationService,
    ) {}

    /**
     * OpenAI-compatible function-calling schema (used by the local LM Studio
     * / Ollama endpoint via ConciergeService — see topic in that class).
     */
    public static function definitions(): array
    {
        return array_map(
            fn (array $tool) => ['type' => 'function', 'function' => $tool],
            [
                [
                    'name' => 'search_knowledge',
                    'description' => 'Search the villa\'s approved knowledge base for facts about the villa: policies, facilities, dining, transport, and FAQs. Always use this instead of answering villa-fact questions from memory. Returns up to 5 matching entries.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'Keywords from the guest question, e.g. "late check-in" or "bathtub"'],
                            'category' => [
                                'type' => 'string',
                                'enum' => ['general', 'facilities', 'policies', 'dining', 'transport', 'faq'],
                                'description' => 'Optional category filter',
                            ],
                        ],
                        'required' => ['query'],
                    ],
                ],
                [
                    'name' => 'search_units',
                    'description' => 'Search villa types that fit the guest\'s dates and party size, with real-time availability and total price already checked. Use this whenever a guest describes what they want (dates, guests, view, budget) rather than naming one villa by name.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'check_in' => ['type' => 'string', 'description' => 'Check-in date, YYYY-MM-DD'],
                            'check_out' => ['type' => 'string', 'description' => 'Check-out date, YYYY-MM-DD'],
                            'adults' => ['type' => 'integer', 'minimum' => 1],
                            'children' => ['type' => 'integer', 'minimum' => 0],
                            'view_type' => ['type' => 'string', 'description' => 'e.g. mountain, garden, pool — optional preference'],
                        ],
                        'required' => ['check_in', 'check_out', 'adults'],
                    ],
                ],
                [
                    'name' => 'get_unit_detail',
                    'description' => 'Get full details and photos for one villa type by its slug (from a previous search_units result). Use this when the guest asks to see more about, or see photos of, a specific villa.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'unit_type_slug' => ['type' => 'string'],
                            'image_tag' => ['type' => 'string', 'description' => 'Optional filter, e.g. "bathroom", "bathtub", "view", "pool"'],
                        ],
                        'required' => ['unit_type_slug'],
                    ],
                ],
                [
                    'name' => 'check_availability',
                    'description' => 'Get the current, real-time availability and exact total price for one villa type over specific dates. ALWAYS call this before confirming a price or telling a guest a villa is available — never state a price or availability from memory.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'unit_type_slug' => ['type' => 'string'],
                            'check_in' => ['type' => 'string'],
                            'check_out' => ['type' => 'string'],
                            'extra_bed' => ['type' => 'boolean'],
                        ],
                        'required' => ['unit_type_slug', 'check_in', 'check_out'],
                    ],
                ],
                [
                    'name' => 'create_booking_request',
                    'description' => 'Create a reservation request after the guest confirms the villa and dates and you have their name and phone. This re-checks availability before booking. It does not charge payment — it creates a pending reservation for the villa to confirm.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'unit_type_slug' => ['type' => 'string'],
                            'check_in' => ['type' => 'string'],
                            'check_out' => ['type' => 'string'],
                            'adults' => ['type' => 'integer'],
                            'children' => ['type' => 'integer'],
                            'units' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Number of villas, default 1'],
                            'extra_bed' => ['type' => 'boolean'],
                            'guest_name' => ['type' => 'string'],
                            'guest_email' => ['type' => 'string'],
                            'guest_phone' => ['type' => 'string'],
                            'notes' => ['type' => 'string'],
                        ],
                        'required' => ['unit_type_slug', 'check_in', 'check_out', 'adults', 'guest_name', 'guest_phone'],
                    ],
                ],
                [
                    'name' => 'request_human_handover',
                    'description' => 'Hand this conversation over to a human villa staff member. Use this for special requests, complaints, group bookings, negotiated rates, unusual cancellations, payment problems, or any question you cannot answer confidently from the available tools. Always write a clear summary so staff do not need to ask the guest to repeat themselves.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'reason' => [
                                'type' => 'string',
                                'enum' => ['special_request', 'complaint', 'group_booking', 'negotiated_rate', 'unusual_cancellation', 'payment_issue', 'low_confidence'],
                            ],
                            'summary' => ['type' => 'string', 'description' => 'What the guest wants and the relevant context gathered so far, written for a staff member who has not seen this conversation'],
                        ],
                        'required' => ['reason', 'summary'],
                    ],
                ],
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{text: string, ui: array|null}
     */
    public function dispatch(string $name, array $input): array
    {
        return match ($name) {
            'search_knowledge' => $this->searchKnowledge($input),
            'search_units' => $this->searchUnits($input),
            'get_unit_detail' => $this->getUnitDetail($input),
            'check_availability' => $this->checkAvailability($input),
            'create_booking_request' => $this->createBookingRequest($input),
            'request_human_handover' => $this->requestHumanHandover($input),
            default => ['text' => "Unknown tool: {$name}", 'ui' => null],
        };
    }

    /**
     * Active entries in the category (or all of them) that mention the query.
     *
     * @return Collection<int, VillaKnowledgeItem>
     */
    private function matchingKnowledge(string $query, ?string $category): Collection
    {
        $words = collect(preg_split('/\s+/', Str::lower($query)))->filter();

        return $this->villa->knowledgeItems()
            ->where('is_active', true)
            ->when($category, fn ($q) => $q->where('category', $category))
            ->get()
            ->filter(function (VillaKnowledgeItem $item) use ($query, $words) {
                if ($query === '') {
                    return true;
                }

                $haystack = Str::lower($item->title.' '.$item->body.' '.implode(' ', $item->tags ?? []));

                return Str::contains($haystack, Str::lower($query))
                    || $words->contains(fn ($word) => Str::contains($haystack, $word));
            })
            ->take(5);
    }

    private function searchKnowledge(array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        $category = $input['category'] ?? null;
        $items = $this->matchingKnowledge($query, $category);

        // The model often guesses the category (a pet question filed under "policies" while the
        // entry is a FAQ); a miss inside one category is retried across all of them.
        if ($items->isEmpty() && filled($category)) {
            $items = $this->matchingKnowledge($query, null);
        }

        if ($items->isEmpty()) {
            return [
                'text' => 'No matching knowledge base entry was found. Do not guess the answer — tell the guest you will check with the team, or call request_human_handover.',
                'ui' => null,
            ];
        }

        $results = $items->map(fn (VillaKnowledgeItem $item) => [
            'category' => $item->category,
            'title' => $item->translatedTitle($this->locale),
            'body' => $item->translatedBody($this->locale),
        ])->values()->all();

        return ['text' => json_encode($results, JSON_UNESCAPED_UNICODE), 'ui' => null];
    }

    private function searchUnits(array $input): array
    {
        [$checkIn, $checkOut, $nights] = $this->parseStay($input['check_in'], $input['check_out']);
        $adults = (int) $input['adults'];
        $children = (int) ($input['children'] ?? 0);
        $viewType = $input['view_type'] ?? null;

        if ($nights < 1) {
            return ['text' => 'check_out must be after check_in.', 'ui' => null];
        }

        $candidates = $this->villa->unitTypes()
            ->where('is_active', true)
            ->get()
            ->filter(fn (UnitType $rt) => $this->reservations->fitsOccupancy($rt, $adults, $children, 1))
            ->when($viewType, fn ($c) => $c->filter(fn (UnitType $rt) => $rt->view_type === $viewType));

        $matches = [];
        foreach ($candidates as $unitType) {
            $stay = $this->reservations->quote($unitType, $checkIn, $checkOut);
            if (! $stay) {
                continue;
            }

            $thumbnail = $unitType->images->first();

            $matches[] = [
                'unit_type_slug' => $unitType->slug,
                'name' => $unitType->translatedName($this->locale),
                'size_sqm' => $unitType->size_sqm,
                'view_type' => $unitType->view_type,
                'max_adults' => $unitType->max_adults,
                'max_children' => $unitType->max_children,
                'breakfast_included' => $unitType->breakfast_included,
                'nights' => $nights,
                'total_price' => $stay['unit_total'],
                'currency' => $this->villa->currency,
                'min_available_units' => $stay['min_available_units'],
                'thumbnail_url' => $thumbnail?->image_source,
            ];
        }

        if (empty($matches)) {
            return [
                'text' => 'No villa type has availability for every night of that stay for this party size. Tell the guest honestly and offer to check different dates, or call request_human_handover if they want to wait-list.',
                'ui' => null,
            ];
        }

        usort($matches, fn ($a, $b) => $a['total_price'] <=> $b['total_price']);

        return [
            'text' => json_encode($matches, JSON_UNESCAPED_UNICODE),
            'ui' => [
                'type' => 'unit_results',
                'check_in' => $input['check_in'],
                'check_out' => $input['check_out'],
                'units' => $matches,
            ],
        ];
    }

    private function getUnitDetail(array $input): array
    {
        $unitType = $this->findUnitType($input['unit_type_slug']);
        if (! $unitType) {
            return ['text' => 'Villa type not found.', 'ui' => null];
        }

        $images = $unitType->images;
        $tag = $input['image_tag'] ?? null;
        if ($tag) {
            $images = $images->filter(fn ($img) => $img->hasTag($tag));
        }

        $detail = [
            'unit_type_slug' => $unitType->slug,
            'name' => $unitType->translatedName($this->locale),
            'description' => $unitType->translatedDescription($this->locale),
            'size_sqm' => $unitType->size_sqm,
            'bed_config' => $unitType->bed_config,
            'view_type' => $unitType->view_type,
            'max_adults' => $unitType->max_adults,
            'max_children' => $unitType->max_children,
            'breakfast_included' => $unitType->breakfast_included,
            'extra_bed_available' => $unitType->extra_bed_available,
            'extra_bed_price' => $unitType->extra_bed_price,
            'amenities' => $unitType->amenities,
            'starting_price' => $unitType->base_price,
            'currency' => $this->villa->currency,
            'note' => 'starting_price is indicative only — always call check_availability for the exact price on real dates.',
            'images' => $images->map(fn ($img) => [
                'url' => $img->image_source,
                'tags' => $img->tags,
                'alt' => $img->alt_text,
            ])->values()->all(),
        ];

        return [
            'text' => json_encode($detail, JSON_UNESCAPED_UNICODE),
            'ui' => ['type' => 'unit_detail', 'unit' => $detail],
        ];
    }

    private function checkAvailability(array $input): array
    {
        $unitType = $this->findUnitType($input['unit_type_slug']);
        if (! $unitType) {
            return ['text' => 'Villa type not found.', 'ui' => null];
        }

        [$checkIn, $checkOut, $nights] = $this->parseStay($input['check_in'], $input['check_out']);
        if ($nights < 1) {
            return ['text' => 'check_out must be after check_in.', 'ui' => null];
        }

        $extraBed = (bool) ($input['extra_bed'] ?? false);
        $stay = $this->reservations->quote($unitType, $checkIn, $checkOut, extraBed: $extraBed);

        if (! $stay) {
            return [
                'text' => json_encode([
                    'available' => false,
                    'unit_type_slug' => $unitType->slug,
                    'message' => 'Not every night in this range has availability for this villa type.',
                ], JSON_UNESCAPED_UNICODE),
                'ui' => ['type' => 'availability', 'available' => false, 'unit_type_slug' => $unitType->slug],
            ];
        }

        $result = [
            'available' => true,
            'unit_type_slug' => $unitType->slug,
            'name' => $unitType->translatedName($this->locale),
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut->toDateString(),
            'nights' => $nights,
            'nightly_breakdown' => $stay['nightly'],
            'unit_total' => $stay['unit_total'],
            'extra_bed_total' => $stay['extra_bed_total'],
            'grand_total' => $stay['grand_total'],
            'currency' => $this->villa->currency,
            'min_available_units' => $stay['min_available_units'],
        ];

        return [
            'text' => json_encode($result, JSON_UNESCAPED_UNICODE),
            'ui' => ['type' => 'availability', 'available' => true, 'quote' => $result],
        ];
    }

    private function createBookingRequest(array $input): array
    {
        $unitType = $this->findUnitType($input['unit_type_slug']);
        if (! $unitType) {
            return ['text' => 'Villa type not found.', 'ui' => null];
        }

        [$checkIn, $checkOut, $nights] = $this->parseStay($input['check_in'], $input['check_out']);
        if ($nights < 1) {
            return ['text' => 'check_out must be after check_in.', 'ui' => null];
        }

        $units = max(1, (int) ($input['units'] ?? 1));

        if (! $this->reservations->fitsOccupancy($unitType, (int) $input['adults'], (int) ($input['children'] ?? 0), $units)) {
            return ['text' => 'This party does not fit that villa type for the requested number of villas. Suggest another villa type or more villas.', 'ui' => null];
        }

        $booking = $this->reservations->createRequest($this->villa, $unitType, [
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'adults' => (int) $input['adults'],
            'children' => (int) ($input['children'] ?? 0),
            'units' => $units,
            'extra_bed' => (bool) ($input['extra_bed'] ?? false),
            'guest_name' => $input['guest_name'],
            'guest_email' => $input['guest_email'] ?? null,
            'guest_phone' => $input['guest_phone'],
            'notes' => $input['notes'] ?? null,
        ], $this->conversation);

        if (! $booking) {
            return [
                'text' => 'Villa is no longer available for these exact dates — availability may have just changed. Call check_availability again or offer alternative dates.',
                'ui' => null,
            ];
        }

        $payload = [
            'booking_reference' => $booking->reference,
            'unit_type_slug' => $unitType->slug,
            'name' => $unitType->translatedName($this->locale),
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut->toDateString(),
            'nights' => $nights,
            'units' => $units,
            'total_price' => (float) $booking->total_price,
            'currency' => $this->villa->currency,
            'status' => 'pending_confirmation',
        ];

        return [
            'text' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'ui' => ['type' => 'booking_confirmation', 'booking' => $payload],
        ];
    }

    private function requestHumanHandover(array $input): array
    {
        $reason = $input['reason'];
        $summary = $input['summary'];

        HandoverRequest::create([
            'conversation_id' => $this->conversation->id,
            'reason' => $reason,
            'summary' => $summary,
            'status' => HandoverRequest::STATUS_OPEN,
        ]);

        $this->conversation->update([
            'status' => Conversation::STATUS_HANDED_OVER,
            'handover_summary' => $summary,
        ]);

        return [
            'text' => json_encode([
                'ok' => true,
                'message' => 'A staff member has been notified and will join this conversation shortly.',
            ], JSON_UNESCAPED_UNICODE),
            'ui' => ['type' => 'handover', 'reason' => $reason, 'summary' => $summary],
        ];
    }

    // --- helpers ---

    private function findUnitType(string $slug): ?UnitType
    {
        return $this->villa->unitTypes()->where('slug', $slug)->first();
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: int}
     */
    private function parseStay(string $checkIn, string $checkOut): array
    {
        $in = CarbonImmutable::parse($checkIn)->startOfDay();
        $out = CarbonImmutable::parse($checkOut)->startOfDay();

        return [$in, $out, $in->diffInDays($out)];
    }
}
