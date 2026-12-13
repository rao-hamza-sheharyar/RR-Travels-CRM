<?php

namespace App\Http\Controllers;

use App\Services\BookingStatusPolicy;

use App\Services\CurrentTelnyxLeadScope;
use App\Repositories\CrmRepository;
use App\Services\AuditLogger;
use App\Services\BookingDocumentService;
use App\Services\BookingServicePriceCalculator;
use App\Services\CrmOverviewService;
use App\Services\DraftLifecycleService;
use App\Services\NotificationEngine;
use App\Services\LeadInquiryService;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CrmController extends Controller
{
    // AIRLINE_QUOTES_API_RETIRED_V4
    private const LEAD_STAGES = ['New Lead', 'Quoted', 'Negotiation', 'Payment Pending', 'Ticket Issued', 'Completed'];

    public function __construct(
        private AuditLogger $audit,
        private NotificationEngine $notifications,
        private CrmRepository $records,
        private CrmOverviewService $overview,
    ) {}

    private array $resources = [
        'leads' => 'crm_leads',
        'customers' => 'crm_customers',
        'packages' => 'travel_packages',
        'bookings' => 'bookings',
        'tasks' => 'crm_tasks',
        'payments' => 'payments',
        'visa-cases' => 'visa_cases',
        'commissions' => 'commissions',
    ];

    public function overview(Request $request): JsonResponse
    {
        return response()->json($this->overview->summary($request->only(['period', 'date_from', 'date_to'])));
    }

    public function index(Request $request, string $resource): JsonResponse
    {
        $this->authorizeResource($request, $resource, 'read');
        $table = $this->table($resource);
        $draftIds = app(DraftLifecycleService::class)->activeDraftIds($resource);
        $listLimit = $resource === 'bookings' ? 5000 : 500;

        // CRM_BOOKING_SQL_PREFILTER_V4_20261008
        if (
            $resource === 'bookings'
            && $request->query('view') === 'list'
        ) {
            $records =
                DB::table($table)
                    ->where(
                        'booking_no',
                        'not like',
                        'LEGACY-%'
                    )
                    ->orderByDesc(
                        'updated_at'
                    )
                    ->limit(
                        $listLimit
                    )
                    ->get()
                    ->reject(
                        fn ($record) =>
                            $draftIds->contains(
                                (int) (
                                    $record->id
                                    ?? 0
                                )
                            )
                    )
                    ->values();
        } else {
            $records =
                $this->records
                    ->list(
                        $table,
                        $listLimit
                    )
                    ->reject(
                        fn ($record) =>
                            $draftIds->contains(
                                (int) (
                                    $record->id
                                    ?? 0
                                )
                            )
                    )
                    ->values();

            if ($resource === 'bookings') {
                $records =
                    $records
                        ->reject(
                            fn ($record) =>
                                str_starts_with(
                                    (string) (
                                        $record->booking_no
                                        ?? ''
                                    ),
                                    'LEGACY-'
                                )
                        )
                        ->values();
            }
        }
        // CURRENT_OPERATIONAL_LEADS:
        // Preserve Meta Ads, Google Sheet, manual and all other
        // non-WhatsApp leads. For WhatsApp sources, show only leads
        // linked to the current Telnyx WhatsApp integration.
        if ($resource === 'leads') {
            // CRM_CORE_PERFORMANCE_V2_20261008
            $legacyWhatsappSources = [
                'whatsapp',
                'whatsapp_campaign_response',
            ];

            $whatsappCandidateLeadIds =
                $records
                    ->filter(
                        function ($record) use (
                            $legacyWhatsappSources
                        ): bool {
                            return in_array(
                                strtolower(
                                    trim(
                                        (string) (
                                            $record->source
                                            ?? ''
                                        )
                                    )
                                ),
                                $legacyWhatsappSources,
                                true
                            );
                        }
                    )
                    ->pluck('id')
                    ->filter()
                    ->map(
                        fn ($id): int =>
                            (int) $id
                    )
                    ->values();

            $currentTelnyxLeadIds =
                $whatsappCandidateLeadIds
                    ->isEmpty()
                    ? collect()
                    : CurrentTelnyxLeadScope::apply(
                        DB::table('crm_leads')
                            ->whereIn(
                                'crm_leads.id',
                                $whatsappCandidateLeadIds
                                    ->all()
                            )
                    )
                        ->pluck(
                            'crm_leads.id'
                        )
                        ->map(
                            fn ($id): int =>
                                (int) $id
                        )
                        ->values();

            $records = $records
                ->filter(function ($record) use (
                    $currentTelnyxLeadIds,
                    $legacyWhatsappSources
                ): bool {
                    $source = strtolower(
                        trim((string) ($record->source ?? ''))
                    );

                    // All non-WhatsApp sources remain visible.
                    if (! in_array(
                        $source,
                        $legacyWhatsappSources,
                        true
                    )) {
                        return true;
                    }

                    // WhatsApp sources remain visible only when linked
                    // with the active Telnyx integration.
                    return $currentTelnyxLeadIds->contains(
                        (int) ($record->id ?? 0)
                    );
                })
                ->values();
        }

        if ($resource === 'leads' && ! $request->user()?->canViewAllInquiries()) {
            $user = $request->user();
            $records = $records->filter(fn ($record) =>
                (int) ($record->assigned_agent_id ?? 0) === (int) $user->id
            )->values();
        }

        if ($resource === 'bookings') {
            $records =
                $this->filterAgentBookingRecords(
                    $records,
                    $request
                );

            // CRM_BOOKING_LIST_FAST_V2_20261008
            if (
                $request->query('view')
                !== 'list'
            ) {
                $records =
                    $this->enrichBookingRecords(
                        $records
                    );
            }
        }

        if ($resource === 'payments') {
            $records = $this->enrichPaymentRecords($records);
            $records = $records->filter(fn ($record) => empty($record['booking_archived'] ?? false))->values();
            $records = $this->filterAgentPaymentRecords($records, $request);
        }

        return response()->json($records);
    }


    // BOOKING_EDITOR_EXACT_RECORD_V1_20261008
    public function bookingEditorRecord(
        Request $request,
        int $bookingId
    ): JsonResponse {
        $this->authorizeResource(
            $request,
            'bookings',
            'read'
        );

        $this->authorizeBookingAccess(
            $request,
            $bookingId
        );

        $booking =
            $this->records->find(
                'bookings',
                $bookingId
            );

        abort_unless(
            $booking,
            404,
            'Booking was not found.'
        );

        abort_if(
            str_starts_with(
                (string) (
                    $booking['booking_no']
                    ?? ''
                ),
                'LEGACY-'
            ),
            404,
            'Legacy booking is not available in the live booking editor.'
        );

        $draftIds =
            app(
                DraftLifecycleService::class
            )->activeDraftIds(
                'bookings'
            );

        abort_if(
            $draftIds->contains(
                $bookingId
            ),
            404,
            'Draft booking is not available in this editor.'
        );

        return response()->json(
            $this->enrichBookingRecord(
                $booking
            )
        );
    }


    public function bookingsManager(Request $request): JsonResponse
    {
        $this->authorizeResource($request, 'bookings', 'read');
        abort_unless(Schema::hasTable('bookings'), 404, 'Bookings table is not available.');

        $columns = Schema::getColumnListing('bookings');
        $has = fn (string $column): bool => in_array($column, $columns, true);
        $perPage = (int) $request->query('per_page', 25);
        $perPage = in_array($perPage, [25, 50, 100], true) ? $perPage : 25;
        $page = max(1, (int) $request->query('page', 1));
        $status = strtolower(trim((string) $request->query('status', 'all')));
        $search = trim((string) $request->query('search', ''));
        $agent = trim((string) $request->query('agent', ''));
        $service = trim((string) $request->query('service', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        // LEGACY_DUPLICATE_L_TAG_V1
        $query = DB::table('bookings')
            ->addSelect('bookings.*')
            ->selectRaw(
                "EXISTS (
                    SELECT 1
                    FROM legacy_panel_import_map legacy_duplicate_map
                    WHERE legacy_duplicate_map.entity = ?
                      AND legacy_duplicate_map.local_id = bookings.id
                      AND legacy_duplicate_map.legacy_id LIKE ?
                ) AS is_legacy_duplicate",
                ['booking_duplicate', '%|duplicate|%']
            );

        // BOOKING_MANAGER_HIDE_LEGACY_V1_20260915
        if ($has('booking_no')) {
            $query->where(
                'bookings.booking_no',
                'not like',
                'LEGACY-%'
            );
        }

        $this->scopeBookingsForUser($query, $request, 'bookings');

        if ($search !== '') {
            $searchColumns = array_values(array_filter([
                'booking_no', 'customer_name', 'customer_phone', 'phone_no', 'customer_email', 'email', 'name', 'postal_code', 'destination_airport', 'visa_destination_country', 'hotel_city', 'hotel_country',
            ], $has));
            if ($searchColumns !== []) {
                $query->where(function ($inner) use ($searchColumns, $search): void {
                    foreach ($searchColumns as $column) {
                        $inner->orWhere("bookings.{$column}", 'like', "%{$search}%");
                    }
                });
            }
        }

        if ($agent !== '' && $has('agent_name')) {
            $query->where('bookings.agent_name', $agent);
        }

        if ($service !== '' && $has('services')) {
            $query->where('bookings.services', 'like', "%{$service}%");
        }

        $bookingDateColumn = $has('booking_date') ? 'booking_date' : ($has('created_at') ? 'created_at' : null);
        if ($dateFrom !== '' && $bookingDateColumn) {
            $query->whereDate("bookings.{$bookingDateColumn}", '>=', $dateFrom);
        }
        if ($dateTo !== '' && $bookingDateColumn) {
            $query->whereDate("bookings.{$bookingDateColumn}", '<=', $dateTo);
        }

        $travelColumns = array_values(array_filter([
            'departure_date', 'visa_expected_travel_date', 'hotel_check_in_date', 'transport_pickup_date', 'booking_date', 'created_at',
        ], $has));
        $travelExpr = $travelColumns === []
            ? 'bookings.id'
            : 'COALESCE('.implode(', ', array_map(fn (string $column): string => "bookings.{$column}", $travelColumns)).')';
        $today = now()->toDateString();

        $totalColumns = array_values(array_filter(['total_amount', 'sale_price', 'passenger_total', 'visa_total_amount', 'hotel_total_amount', 'transport_total_amount'], $has));
        $totalExpr = $totalColumns === []
            ? '0'
            : 'COALESCE('.implode(', ', array_map(fn (string $column): string => "NULLIF(bookings.{$column}, 0)", $totalColumns)).', 0)';
        $paidExpr = $has('paid_amount') ? 'COALESCE(bookings.paid_amount, 0)' : '0';

        match ($status) {
            'today' => $bookingDateColumn ? $query->whereDate("bookings.{$bookingDateColumn}", $today) : null,
            'upcoming' => $query->whereRaw("DATE({$travelExpr}) >= ?", [$today]),
            'past' => $query->whereRaw("DATE({$travelExpr}) < ?", [$today]),
            'pending_payment' => $query->whereRaw("{$totalExpr} > {$paidExpr}"),
            'paid' => $query->whereRaw("{$totalExpr} > 0 AND {$paidExpr} >= {$totalExpr}"),
            'draft' => $query->where(function ($inner) use ($has): void {
                if ($has('status')) {
                    $inner->whereIn(DB::raw('LOWER(bookings.status)'), ['draft', 'deleted', 'archived']);
                }
                if ($has('deleted_at')) {
                    $inner->orWhereNotNull('bookings.deleted_at');
                }
            }),
            // BOOKING_STATUS_SHARED_POLICY_V1_20261007
            'pending' => $has('status')
                ? $query->whereIn(
                    DB::raw(
                        'LOWER(TRIM(COALESCE(bookings.status, "")))'
                    ),
                    BookingStatusPolicy::forBucket(
                        'pending'
                    )
                )
                : null,

            'issued' => $has('status')
                ? $query->whereIn(
                    DB::raw(
                        'LOWER(TRIM(COALESCE(bookings.status, "")))'
                    ),
                    BookingStatusPolicy::forBucket(
                        'issued'
                    )
                )
                : null,

            'hold' => $has('status')
                ? $query->whereIn(
                    DB::raw(
                        'LOWER(TRIM(COALESCE(bookings.status, "")))'
                    ),
                    BookingStatusPolicy::forBucket(
                        'hold'
                    )
                )
                : null,

            'cancelled' => $has('status')
                ? $query->whereIn(
                    DB::raw(
                        'LOWER(TRIM(COALESCE(bookings.status, "")))'
                    ),
                    BookingStatusPolicy::forBucket(
                        'cancelled'
                    )
                )
                : null,

            default => null,
        };

        $total = (clone $query)->count();
        $rows = $query
            ->orderByDesc($has('booking_date') ? 'bookings.booking_date' : 'bookings.id')
            ->orderByDesc('bookings.id')
            ->forPage($page, $perPage)
            ->get();

        // ALL_BOOKINGS_BATCH_LIST_V1_20261009
        // List view needs summary fields only. Full booking/payment/hotel
        // enrichment remains on the exact booking editor endpoint.
        $enriched =
            $this->formatBookingManagerRowsFast(
                $rows,
                $request
            );

        $agentsQuery = $has('agent_name')
            ? DB::table('bookings')
                ->whereNotNull('agent_name')
                ->where('agent_name', '<>', '')
                ->when(
                    $has('booking_no'),
                    fn ($query) =>
                        $query->where(
                            'booking_no',
                            'not like',
                            'LEGACY-%'
                        )
                )
            : null;
        if ($agentsQuery) {
            $this->scopeBookingsForUser($agentsQuery, $request, 'bookings');
        }
        $agents = $agentsQuery
            ? $agentsQuery->distinct()->orderBy('agent_name')->pluck('agent_name')->values()
            : collect();

        return response()->json([
            'data' => $enriched,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'filters' => [
                'agents' => $agents,
                'services' => ['Flight', 'Visa', 'Hotel', 'Transportation', 'Others'],
            ],
        ]);
    }

    public function store(Request $request, string $resource): JsonResponse
    {
        $this->authorizeResource($request, $resource, 'create');
        $this->hydratePaymentRequest($request, $resource);
        $table = $this->table($resource);
        // BOOKING_VALIDATION_DEBUG_V1
        try {
            $validated = $this->validated($request, $resource);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            if ($resource === 'bookings') {
                Log::warning('BOOKING_VALIDATION_DEBUG_V1', [
                    'user_id' => $request->user()?->id,
                    'user_name' => $request->user()?->name,
                    'errors' => $exception->errors(),
                ]);
            }

            throw $exception;
        }
        $paymentRows = $resource === 'bookings' ? ($validated['payment_rows'] ?? []) : null;
        $passengerRows = $resource === 'bookings' ? ($validated['passengers'] ?? []) : null;
        $additionalHotels = $resource === 'bookings' ? ($validated['additional_hotels'] ?? []) : null;
        unset($validated['payment_rows'], $validated['payment_delete_ids'], $validated['passengers'], $validated['additional_hotels']);
        $this->redactCardInput($request, $paymentRows);
        $data = $this->onlyExistingColumns($table, $this->normalizeRelationships($resource, $validated, $passengerRows));
        if ($resource === 'bookings') {
            $data = $this->applyAuthenticatedBookingOwner($data, $request);
            $data = $this->applyAuthenticatedBookingCreator($data, $request);
        }
        $record = DB::transaction(function () use ($table, $data, $resource, $paymentRows, $passengerRows, $additionalHotels): array {
            $created = $this->records->create($table, $data);
            if ($resource === 'bookings') {
                $this->syncBookingPassengers($created, $passengerRows ?? []);
                $this->syncBookingHotels($created, $additionalHotels ?? []);
            }

            if ($resource !== 'bookings') {
                return $created;
            }

            $created = $this->syncBookingPaymentRows(
                $created,
                $paymentRows ?? []
            );

            app(
                \App\Services\BookingPaymentBankBookSyncService::class
            )->syncBooking(
                (int) $created['id'],
                auth()->id()
            );

            return $this->enrichBookingRecord($created);
        });
        $this->audit->log($request, $resource.'.created', $table, (int) $record['id'], null, $record);
        $this->dispatchNotificationEvent($resource, $record);

        if ($resource === 'bookings') {
            app(LeadInquiryService::class)->markConvertedFromBooking($record);
            try {
                app(BookingDocumentService::class)->ensureForBooking((int) $record['id']);
            } catch (\Throwable $exception) {
                Log::error('Booking document generation failed.', [
                    'booking_id' => $record['id'],
                    'message' => $exception->getMessage(),
                ]);

                if (in_array($request->user()?->role, ['Super Admin', 'Admin'], true)) {
                    $record['receipt_warning'] = 'Receipt/invoice generation failed. A Super Admin can repair it from the booking documents command.';
                }
            }
        }

        return response()->json($record, 201);
    }

    // NORMAL_BOOKING_DUPLICATE_V1
    public function duplicateBooking(
        Request $request,
        int $booking
    ): JsonResponse {
        $this->authorizeResource(
            $request,
            'bookings',
            'create'
        );

        $this->authorizeBookingAccess(
            $request,
            $booking
        );

        $source = DB::table('bookings')
            ->where('id', $booking)
            ->first();

        abort_unless(
            $source,
            404,
            'Booking not found.'
        );

        $sourceNo = trim(
            (string) ($source->booking_no ?? '')
        );

        abort_if(
            $sourceNo === ''
                || str_starts_with(
                    $sourceNo,
                    'LEGACY-'
                ),
            422,
            'Legacy bookings must be duplicated from the Legacy Booking screen.'
        );

        abort_if(
            filled($source->deleted_at ?? null),
            422,
            'Archived booking cannot be duplicated.'
        );

        $record = DB::transaction(
            function () use (
                $request,
                $source,
                $sourceNo
            ): array {
                $data = (array) $source;

                unset($data['id']);

                $now = now();

                $data['booking_no'] =
                    $this->nextBookingNumber();

                if (
                    Schema::hasColumn(
                        'bookings',
                        'booking_date'
                    )
                ) {
                    $data['booking_date'] =
                        now('Europe/London')
                            ->toDateString();
                }

                if (
                    Schema::hasColumn(
                        'bookings',
                        'status'
                    )
                ) {
                    $data['status'] = 'Inquiry';
                }

                if (
                    Schema::hasColumn(
                        'bookings',
                        'paid_amount'
                    )
                ) {
                    $data['paid_amount'] = '0.00';
                }

                if (
                    Schema::hasColumn(
                        'bookings',
                        'due_date'
                    )
                ) {
                    $data['due_date'] = null;
                }

                if (
                    Schema::hasColumn(
                        'bookings',
                        'receipt_mode'
                    )
                ) {
                    $data['receipt_mode'] = null;
                }

                if (
                    Schema::hasColumn(
                        'bookings',
                        'lead_id'
                    )
                ) {
                    $data['lead_id'] = null;
                }

                if (
                    Schema::hasColumn(
                        'bookings',
                        'deleted_at'
                    )
                ) {
                    $data['deleted_at'] = null;
                }

                $data['created_at'] = $now;
                $data['updated_at'] = $now;

                $data =
                    $this->applyAuthenticatedBookingOwner(
                        $data,
                        $request
                    );

                $data =
                    $this->applyAuthenticatedBookingCreator(
                        $data,
                        $request
                    );

                if (
                    Schema::hasColumn(
                        'bookings',
                        'booking_note'
                    )
                ) {
                    $existingNote = trim(
                        (string) (
                            $data['booking_note']
                            ?? ''
                        )
                    );

                    $userName = trim(
                        (string) (
                            $request->user()?->name
                            ?: 'CRM User'
                        )
                    );

                    $origin =
                        'Duplicated from '
                        .$sourceNo
                        .' on '
                        .now('Europe/London')
                            ->format('d-M-Y H:i')
                        .' by '
                        .$userName
                        .'.';

                    $data['booking_note'] =
                        $existingNote === ''
                            ? $origin
                            : $existingNote
                                ."\n\n"
                                .$origin;
                }

                $newId = DB::table('bookings')
                    ->insertGetId($data);

                if (
                    Schema::hasTable(
                        'booking_passengers'
                    )
                ) {
                    $passengers =
                        DB::table(
                            'booking_passengers'
                        )
                            ->where(
                                'booking_id',
                                $source->id
                            )
                            ->orderBy('id')
                            ->get();

                    foreach (
                        $passengers
                        as $passenger
                    ) {
                        $row =
                            (array) $passenger;

                        unset(
                            $row['id'],
                            $row['booking_id'],
                            $row['created_at'],
                            $row['updated_at']
                        );

                        $row['booking_id'] =
                            $newId;

                        $row['created_at'] =
                            $now;

                        $row['updated_at'] =
                            $now;

                        DB::table(
                            'booking_passengers'
                        )->insert($row);
                    }
                }

                $created =
                    DB::table('bookings')
                        ->where('id', $newId)
                        ->first();

                return $this->enrichBookingRecord(
                    (array) $created
                );
            }
        );

        $this->audit->log(
            $request,
            'bookings.duplicated',
            'bookings',
            (int) $record['id'],
            null,
            $record
        );

        $this->dispatchNotificationEvent(
            'bookings',
            $record
        );

        try {
            app(BookingDocumentService::class)
                ->ensureForBooking(
                    (int) $record['id']
                );
        } catch (\Throwable $exception) {
            Log::error(
                'Duplicated booking document generation failed.',
                [
                    'booking_id' =>
                        $record['id'],
                    'message' =>
                        $exception->getMessage(),
                ]
            );

            $record['receipt_warning'] =
                'Booking duplicated successfully, but its document could not be generated.';
        }

        return response()->json(
            [
                'message' =>
                    $sourceNo
                    .' duplicated as '
                    .$record['booking_no']
                    .'.',

                'source_booking_id' =>
                    $booking,

                'source_booking_no' =>
                    $sourceNo,

                'booking' =>
                    $record,
            ],
            201
        );
    }

    public function update(Request $request, string $resource, int $id): JsonResponse
    {
        $this->authorizeResource($request, $resource, 'update');
        if ($resource === 'leads') {
            $this->authorizeLeadAccess($request, $id);
        }
        if ($resource === 'bookings') {
            $this->authorizeBookingAccess($request, $id);
        }
        $this->hydratePaymentRequest($request, $resource);
        $table = $this->table($resource);
        $existingBooking = null;
        $usingExistingServicesContext = false;
        if ($resource === 'bookings' && ! $request->has('services')) {
            $existingBooking = $this->records->find($table, $id) ?? [];
            if (filled($existingBooking['services'] ?? null)) {
                $request->merge(['services' => $existingBooking['services']]);
                $usingExistingServicesContext = true;
            }
        }
        $validated = $this->validated($request, $resource, true);
        $hasPaymentRows = $resource === 'bookings' && array_key_exists('payment_rows', $validated);
        $hasPassengerRows = $resource === 'bookings' && array_key_exists('passengers', $validated);
        $hasAdditionalHotels = $resource === 'bookings' && array_key_exists('additional_hotels', $validated);
        $paymentRows = $hasPaymentRows ? $validated['payment_rows'] : null;
        $paymentDeleteIds = $resource === 'bookings'
            ? ($validated['payment_delete_ids'] ?? [])
            : [];
        $passengerRows = $hasPassengerRows ? $validated['passengers'] : null;
        $additionalHotels = $hasAdditionalHotels ? $validated['additional_hotels'] : null;
        unset($validated['payment_rows'], $validated['payment_delete_ids'], $validated['passengers'], $validated['additional_hotels']);
        $this->redactCardInput($request, $paymentRows);

        // BOOKING_PARTIAL_UPDATE_PRESERVE_EXISTING_V1_20261006
        // PATCH requests must never manufacture values for fields
        // that were not submitted. This protects customer identity
        // and all unrelated booking data during payment-only updates.
        $data = $this->onlyExistingColumns(
            $table,
            $this->normalizeRelationships(
                $resource,
                $validated,
                $passengerRows,
                true
            )
        );

        // JOHN_RR1030_PRESERVE_OWNER_V1
        $johnRr1030Shared =
            $resource === 'bookings'
            && $id === 33
            && (int) ($request->user()?->id ?? 0) === 3
            && DB::table('bookings')
                ->where('id', 33)
                ->where('booking_no', 'RR-1030')
                ->exists();

        if ($resource === 'bookings') {
            if ($johnRr1030Shared) {
                foreach ([
                    'agent_name',
                    'agent_id',
                    'created_by',
                    'created_by_id',
                    'user_id',
                    'assigned_to',
                    'created_by_user_id',
                    'created_by_name',
                    'created_by_role',
                ] as $ownerField) {
                    unset($data[$ownerField]);
                }
            } else {
                $data = $this->applyAuthenticatedBookingOwner(
                    $data,
                    $request,
                    false
                );
            }
            if ($usingExistingServicesContext) {
                unset($data['services']);
            }
            if (! $request->filled('booking_no') || $request->user()?->role === 'Agent') {
                unset($data['booking_no']);
            }
        }
        if ($resource === 'leads' && ! $request->user()?->canViewAllInquiries()) {
            unset($data['assigned_agent_id']);
        }
        $old = $existingBooking ?? $this->records->find($table, $id) ?? [];
        $record = DB::transaction(function () use ($table, $id, $data, $resource, $paymentRows, $paymentDeleteIds, $hasPaymentRows, $passengerRows, $hasPassengerRows, $additionalHotels, $hasAdditionalHotels): array {
            $updated = $this->records->update($table, $id, $data);
            if ($resource === 'bookings' && $hasPassengerRows) {
                $this->syncBookingPassengers($updated, $passengerRows ?? []);
                $updated = $this->records->find($table, $id) ?? $updated;
            }

            if ($resource === 'bookings' && $hasAdditionalHotels) {
                $this->syncBookingHotels($updated, $additionalHotels ?? []);
                $updated = $this->records->find($table, $id) ?? $updated;
            }

            if ($resource !== 'bookings') {
                return $updated;
            }

            if ($hasPaymentRows) {
                $updated = $this->syncBookingPaymentRows(
                    $updated,
                    $paymentRows ?? [],
                    $paymentDeleteIds
                );

                app(
                    \App\Services\BookingPaymentBankBookSyncService::class
                )->syncBooking(
                    (int) $updated['id'],
                    auth()->id()
                );
            }

            return $this->enrichBookingRecord($updated);
        });
        $this->audit->log($request, $resource.'.updated', $table, $id, $old, $record);
        $this->dispatchNotificationEvent($resource, $record, $old);

        if ($resource === 'bookings') {
            app(LeadInquiryService::class)->markConvertedFromBooking($record);

            // BOOKING_DOCUMENT_SYNC_AFTER_UPDATE_V1_20260817
            try {
                app(BookingDocumentService::class)
                    ->ensureForBooking($id);
            } catch (\Throwable $exception) {
                Log::error(
                    'Booking document synchronization failed after booking update.',
                    [
                        'booking_id' => $id,
                        'message' => $exception->getMessage(),
                    ]
                );

                if (
                    in_array(
                        $request->user()?->role,
                        ['Super Admin', 'Admin'],
                        true
                    )
                ) {
                    $record['receipt_warning'] =
                        'Booking saved, but receipt/invoice synchronization failed.';
                }
            }
        }

        return response()->json($record);
    }

    public function destroy(Request $request, string $resource, int $id): JsonResponse
    {
        abort_unless(RbacService::normalizeRole($request->user()?->role) === 'Super Admin', 403, 'Only Super Admin can archive CRM data.');
        $table = $this->table($resource);
        if ($resource === 'bookings') {
            $this->authorizeBookingAccess($request, $id);
        }
        $old = $this->records->find($table, $id) ?? [];

        if ($resource === 'bookings') {
            $draft = app(DraftLifecycleService::class)->draft(
                'bookings',
                $id,
                $request->user()?->id,
                $request->input('reason') ?: 'Booking archived from delete action',
            );
            $this->audit->log($request, 'booking.archived_to_drafts', $table, $id, $old, $draft->toArray());

            return response()->json([
                'deleted' => false,
                'archived' => true,
                'draft_id' => $draft->id,
                'message' => 'Booking and linked records moved to Drafts/Archive.',
            ]);
        }

        $this->records->delete($table, $id);
        $this->audit->log($request, $resource.'.deleted', $table, $id, $old, null);

        return response()->json(['deleted' => true]);
    }

    private function table(string $resource): string
    {
        if (! array_key_exists($resource, $this->resources)) {
            throw new InvalidArgumentException('Unknown CRM resource.');
        }

        return $this->resources[$resource];
    }

    private function onlyExistingColumns(string $table, array $data): array
    {
        return array_intersect_key($data, array_flip(Schema::getColumnListing($table)));
    }

    private function dispatchNotificationEvent(string $resource, array $record, ?array $old = null): void
    {
        match ($resource) {
            'leads' => $this->dispatchLeadNotification($record, $old),
            'bookings' => $old === null ? $this->notifications->bookingCreated($record) : null,
            'payments' => $this->becamePaid($record, $old) ? $this->notifications->paymentReceived($record) : null,
            'visa-cases' => $old !== null ? $this->notifications->visaUpdated($record) : null,
            default => null,
        };
    }

    private function dispatchLeadNotification(array $record, ?array $old = null): void
    {
        $owner = (string) ($record['owner'] ?? '');
        $oldOwner = (string) ($old['owner'] ?? '');

        if ($owner !== '' && $owner !== $oldOwner) {
            $this->notifications->leadAssigned($record);
        }

        $stage = (string) ($record['stage'] ?? '');
        $oldStage = (string) ($old['stage'] ?? '');

        if (in_array($stage, ['Quoted', 'Negotiation', 'Payment Pending'], true) && $stage !== $oldStage) {
            $this->notifications->quoteSent($record);
        }
    }

    private function becamePaid(array $record, ?array $old): bool
    {
        return ($record['status'] ?? null) === 'Paid' && ($old['status'] ?? null) !== 'Paid';
    }

    private function validated(Request $request, string $resource, bool $partial = false): array
    {
        if ($resource === 'bookings') {
            $this->sanitizeBookingServicePayload($request);
        }

        $sometimes = $partial ? 'sometimes' : 'required';
        $bookingServices = collect(explode(',', strtolower((string) $request->input('services', ''))))
            ->map(fn (string $service): string => trim($service))
            ->filter();
        $bookingHasService = fn (string $service): bool => $bookingServices->contains(strtolower($service));
        $bookingHasFlight = $resource === 'bookings' && $bookingHasService('flight');
        $bookingHasVisa = $resource === 'bookings' && $bookingHasService('visa');
        $bookingHasHotel = $resource === 'bookings' && $bookingHasService('hotel');
        $bookingHasTransportation = $resource === 'bookings' && ($bookingHasService('transportation') || $bookingHasService('transport'));

        // BOOKING_OTHERS_SERVICE_V2_20261007
        $bookingHasOthers =
            $resource === 'bookings'
            && (
                $bookingHasService('others')
                || $bookingHasService('other')
            );

        $rules = match ($resource) {
            'leads' => [
                'name' => [$sometimes, 'string', 'max:120'],
                'company' => ['nullable', 'string', 'max:120'],
                'phone' => ['nullable', 'string', 'max:60'],
                'email' => ['nullable', 'email', 'max:160'],
                'destination' => [$sometimes, 'string', 'max:120'],
                'stage' => [$sometimes, Rule::in(self::LEAD_STAGES)],
                'source' => ['nullable', 'string', 'max:80'],
                'owner' => ['nullable', 'string', 'max:80'],
                'travel_date' => ['nullable', 'date'],
                'passenger_count' => ['nullable', 'integer', 'min:1'],
                'lead_score' => ['nullable', Rule::in(['Low', 'Medium', 'High'])],
                'value' => ['nullable', 'numeric', 'min:0'],
                'notes' => ['nullable', 'string'],
            ],
            'customers' => [
                'name' => [$sometimes, 'string', 'max:120'],
                'phone' => ['nullable', 'string', 'max:60'],
                'email' => ['nullable', 'email', 'max:160'],
                'city' => ['nullable', 'string', 'max:80'],
                'passport_no' => ['nullable', 'string', 'max:80'],
                'customer_type' => [$sometimes, Rule::in(['Individual', 'Family', 'Corporate', 'VIP'])],
                'last_trip' => ['nullable', 'string', 'max:120'],
                'lifetime_value' => ['nullable', 'numeric', 'min:0'],
                'notes' => ['nullable', 'string'],
            ],
            'packages' => [
                'title' => [$sometimes, 'string', 'max:160'],
                'destination' => [$sometimes, 'string', 'max:120'],
                'duration' => [$sometimes, 'string', 'max:80'],
                'price' => [$sometimes, 'numeric', 'min:0'],
                'status' => [$sometimes, Rule::in(['Active', 'Draft', 'Paused'])],
                'includes' => ['nullable', 'string'],
            ],
            'bookings' => [
                'lead_id' => ['nullable', 'integer', 'exists:crm_leads,id'],
                'booking_no' => ['nullable', 'string', 'max:40'],
                'booking_date' => [$sometimes, 'date'],
                'customer_name' => [$sometimes, 'string', 'max:120'],
                'customer_phone' => [$sometimes, 'string', 'max:80'],
                'customer_email' => [$partial ? 'sometimes' : 'required', 'email', 'max:160'],
                'customer_address' => ['nullable', 'string', 'max:180'],
                'customer_city' => ['nullable', 'string', 'max:120'],
                'postal_code' => ['nullable', 'string', 'max:40'],
                'phone_no' => [$partial ? 'sometimes' : 'required_without:customer_phone', 'nullable', 'string', 'max:80'],
                'source' => [$sometimes, Rule::notIn(['Select Booking Source']), 'string', 'max:80'],
                'visa_destination_country' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasVisa), 'nullable', 'string', 'max:120'],
                'visa_type' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasVisa), 'nullable', 'string', 'max:120'],
                'visa_applicants' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasVisa), 'nullable', 'integer', 'min:1'],
                'visa_purpose' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasVisa), 'nullable', 'string', 'max:180'],
                'visa_entry_type' => ['nullable', 'string', 'max:80'],
                'visa_validity' => ['nullable', 'string', 'max:120'],
                'visa_expected_travel_date' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasVisa), 'nullable', 'date'],
                'visa_documents_submission_date' => ['nullable', 'date'],
                'visa_processing_type' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasVisa), 'nullable', Rule::in(['Normal', 'Express', 'Super Express'])],
                'visa_fee_embassy' => ['nullable', 'numeric', 'min:0'],
                'visa_service_charge' => ['nullable', 'numeric', 'min:0'],
                'visa_other_charge' => ['nullable', 'numeric', 'min:0'],
                'visa_total_amount' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasVisa), 'nullable', 'numeric', 'min:0'],
                // VISA_SUPPLIER_PAYABLE_V1
                'visa_supplier_payable' => ['nullable', 'numeric', 'min:0'],
                'visa_basic_cost' => ['nullable', 'numeric', 'min:0'],
                'visa_tax_cost' => ['nullable', 'numeric', 'min:0'],
                'visa_apc_cost' => ['nullable', 'numeric', 'min:0'],
                'visa_safi_cost' => ['nullable', 'numeric', 'min:0'],
                'visa_supplier' => ['nullable', 'string', 'max:140'],
                'visa_supplier_agent' => ['nullable', 'string', 'max:120'],
                'visa_supplier_reference' => ['nullable', 'string', 'max:120'],
                'visa_appointment_date' => ['nullable', 'date'],
                'visa_submission_date' => ['nullable', 'date'],
                'visa_decision_date' => ['nullable', 'date'],
                'visa_passport_collection_date' => ['nullable', 'date'],
                'hotel_name' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasHotel), 'nullable', 'string', 'max:180'],
                'hotel_country' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasHotel), 'nullable', 'string', 'max:120'],
                'hotel_city' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasHotel), 'nullable', 'string', 'max:120'],
                'hotel_check_in_date' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasHotel), 'nullable', 'date'],
                'hotel_check_out_date' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasHotel), 'nullable', 'date', 'after_or_equal:hotel_check_in_date'],
                'hotel_nights' => ['nullable', 'integer', 'min:0'],
                'hotel_rooms' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasHotel), 'nullable', 'integer', 'min:1'],
                'hotel_room_type' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasHotel), 'nullable', 'string', 'max:120'],
                'hotel_meal_plan' => ['nullable', 'string', 'max:120'],
                'hotel_guest_type' => ['nullable', Rule::in(['Domestic', 'International'])],
                'lead_guest_name' => ['nullable', 'string', 'max:160'],
                'lead_guest_email' => ['nullable', 'email', 'max:160'],
                'lead_guest_mobile' => ['nullable', 'string', 'max:80'],
                'hotel_supplier' => ['nullable', 'string', 'max:140'],
                'hotel_supplier_agent' => ['nullable', 'string', 'max:120'],
                'hotel_supplier_reference' => ['nullable', 'string', 'max:120'],
                'hotel_confirmation_no' => ['nullable', 'string', 'max:120'],
                'hotel_voucher_no' => ['nullable', 'string', 'max:120'],
                'hotel_room_charges' => ['nullable', 'numeric', 'min:0'],
                'hotel_tax' => ['nullable', 'numeric', 'min:0'],
                'hotel_service_charge' => ['nullable', 'numeric', 'min:0'],
                'hotel_other_charges' => ['nullable', 'numeric', 'min:0'],
                'hotel_total_amount' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasHotel), 'nullable', 'numeric', 'min:0'],
                'transport_pickup_location' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasTransportation), 'nullable', 'string', 'max:180'],
                'transport_dropoff_location' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasTransportation), 'nullable', 'string', 'max:180'],
                'transport_pickup_date' => [Rule::requiredIf(fn (): bool => ! $partial && $bookingHasTransportation), 'nullable', 'date'],
                'transport_pickup_time' => ['nullable', 'string', 'max:20'],
                'transport_vehicle_type' => ['nullable', 'string', 'max:120'],
                'transport_passenger_count' => ['nullable', 'integer', 'min:1'],
                'transport_supplier' => ['nullable', 'string', 'max:140'],
                'transport_supplier_reference' => ['nullable', 'string', 'max:120'],
                'transport_cost' => ['nullable', 'numeric', 'min:0'],
                'transport_service_charge' => ['nullable', 'numeric', 'min:0'],
                'transport_total_amount' => ['nullable', 'numeric', 'min:0'],
                'transport_notes' => ['nullable', 'string'],
                'service_documents_note' => ['nullable', 'string'],
                'agent_name' => [$sometimes, 'string', 'max:120'],
                'booking_brand' => [$sometimes, 'string', 'max:120'],
                'services' => [$sometimes, 'string', 'max:160'],
                'package_title' => [
                    Rule::requiredIf(
                        fn (): bool => $bookingHasOthers
                    ),
                    'nullable',
                    'string',
                    'max:160',
                ],
                'destination' => ['nullable', 'string', 'max:120'],
                'departure_date' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'date'],
                'return_date' => [
                    Rule::excludeIf(fn (): bool => ! $bookingHasFlight),
                    Rule::requiredIf(fn (): bool => ! $partial
                        && $bookingHasFlight
                        && strcasecmp((string) $request->input('flight_type'), 'Return') === 0),
                    'nullable',
                    'date',
                    'after_or_equal:departure_date',
                ],
                'pax' => ['nullable', 'integer', 'min:1'],
                // BOOKING_PAYMENT_STATUS_CONTRACT_V1_20260818
                'status' => ['nullable', Rule::in(['Inquiry', 'Confirmed', 'Pending', 'Partial Paid', 'Paid', 'Ticketed', 'Completed', 'Cancelled'])],
                'total_amount' => [
                    Rule::requiredIf(
                        fn (): bool => $bookingHasOthers
                    ),
                    'nullable',
                    'numeric',
                    $bookingHasOthers
                        ? 'min:0.01'
                        : 'min:0',
                ],
                'paid_amount' => ['nullable', 'numeric', 'min:0'],
                'paying_by' => [$sometimes, Rule::notIn(['Select Payment Party']), 'string', 'max:100'],
                'receipt_mode' => ['nullable', 'string', 'max:100'],
                'due_date' => [$sometimes, 'date'],
                'flight_supplier' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), Rule::notIn(['Select Booking Supplier']), 'nullable', 'string', 'max:120'],
                'supplier_agent' => ['nullable', 'string', 'max:120'],
                'supplier_reference' => ['nullable', 'string', 'max:120'],
                'departure_airport' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'string', 'max:120'],
                'destination_airport' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'string', 'max:120'],
                'via' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'string', 'max:120'],
                'flight_type' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), Rule::notIn(['Select Type']), 'nullable', 'string', 'max:80'],
                'cabin_class' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), Rule::notIn(['Select Flight Class']), 'nullable', 'string', 'max:80'],
                'airline' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), Rule::notIn(['Select Airline']), 'nullable', 'string', 'max:120'],
                'airline_confirmation' => ['nullable', 'string', 'max:80'],
                'pnr' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'string', 'max:80'],
                'gds' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), Rule::notIn(['Select Booking GDS']), 'nullable', 'string', 'max:80'],
                'pnr_expiry' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'date'],
                'fare_expiry' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'date'],
                'pnr_details' => ['nullable', 'string'],
                'booking_note' => ['nullable', 'string'],
                'ticket_cost' => ['nullable', 'numeric', 'min:0'],
                'supplier_payable' => ['nullable', 'numeric', 'min:0'],
                'basic_cost' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'numeric', 'min:0'],
                'tax_cost' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'numeric', 'min:0'],
                'apc_cost' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'numeric', 'min:0'],
                'safi_cost' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'numeric', 'min:0'],
                'additional_expenses' => ['nullable', 'numeric', 'min:0'],
                'bank_fee' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'numeric', 'min:0'],
                'card_fee' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'numeric', 'min:0'],
                'apc_payable' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'numeric', 'min:0'],
                'misc_fee' => [Rule::excludeIf(fn (): bool => ! $bookingHasFlight), Rule::requiredIf(fn (): bool => ! $partial && $bookingHasFlight), 'nullable', 'numeric', 'min:0'],
                'sale_price' => ['nullable', 'numeric', 'min:0'],
                'passenger_title' => ['nullable', 'string', 'max:40'],
                'passenger_first_name' => ['nullable', 'string', 'max:120'],
                'passenger_middle_name' => ['nullable', 'string', 'max:120'],
                'passenger_surname' => ['nullable', 'string', 'max:120'],
                'passenger_dob' => ['nullable', 'date'],
                'passenger_type' => ['nullable', 'string', 'max:40'],
                'passenger_flight_total' => ['nullable', 'numeric', 'min:0'],
                'passenger_hotel_total' => ['nullable', 'numeric', 'min:0'],
                'passenger_cab_total' => ['nullable', 'numeric', 'min:0'],
                'passenger_fee' => ['nullable', 'numeric', 'min:0'],
                'passenger_total' => ['nullable', 'numeric', 'min:0'],
                'passenger_rows' => ['nullable', 'string'],
                // BOOKING_MULTIPLE_HOTELS_V1
                'additional_hotels' => ['nullable', 'array', 'max:20'],
                'additional_hotels.*.hotel_name' => ['required', 'string', 'max:180'],
                'additional_hotels.*.hotel_country' => ['required', 'string', 'max:120'],
                'additional_hotels.*.hotel_city' => ['required', 'string', 'max:120'],
                'additional_hotels.*.hotel_check_in_date' => ['required', 'date'],
                'additional_hotels.*.hotel_check_out_date' => ['required', 'date'],
                'additional_hotels.*.hotel_nights' => ['nullable', 'integer', 'min:0'],
                'additional_hotels.*.hotel_rooms' => ['required', 'integer', 'min:1'],
                'additional_hotels.*.hotel_room_type' => ['required', 'string', 'max:120'],
                'additional_hotels.*.hotel_meal_plan' => ['nullable', 'string', 'max:120'],
                'additional_hotels.*.hotel_guest_type' => ['nullable', 'string', 'max:120'],
                'additional_hotels.*.lead_guest_name' => ['nullable', 'string', 'max:160'],
                'additional_hotels.*.lead_guest_email' => ['nullable', 'email', 'max:180'],
                'additional_hotels.*.lead_guest_mobile' => ['nullable', 'string', 'max:80'],
                'additional_hotels.*.hotel_supplier' => ['nullable', 'string', 'max:180'],
                'additional_hotels.*.hotel_supplier_agent' => ['nullable', 'string', 'max:160'],
                'additional_hotels.*.hotel_supplier_reference' => ['nullable', 'string', 'max:160'],
                'additional_hotels.*.hotel_confirmation_no' => ['nullable', 'string', 'max:160'],
                'additional_hotels.*.hotel_voucher_no' => ['nullable', 'string', 'max:160'],
                'additional_hotels.*.hotel_room_charges' => ['nullable', 'numeric', 'min:0'],
                'additional_hotels.*.hotel_tax' => ['nullable', 'numeric', 'min:0'],
                'additional_hotels.*.hotel_service_charge' => ['nullable', 'numeric', 'min:0'],
                'additional_hotels.*.hotel_other_charges' => ['nullable', 'numeric', 'min:0'],
                'additional_hotels.*.hotel_total_amount' => ['required', 'numeric', 'min:0'],
                'passengers' => ['nullable', 'array'],
                'passengers.*.title' => ['nullable', 'string', 'max:40'],
                'passengers.*.first_name' => ['nullable', 'string', 'max:120'],
                'passengers.*.middle_name' => ['nullable', 'string', 'max:120'],
                'passengers.*.surname' => ['nullable', 'string', 'max:120'],
                'passengers.*.dob' => ['nullable', 'date'],
                'passengers.*.passenger_type' => ['nullable', 'string', 'max:40'],
                'passengers.*.flight_amount' => ['nullable', 'numeric', 'min:0'],
                'passengers.*.hotel_amount' => ['nullable', 'numeric', 'min:0'],
                'passengers.*.cab_amount' => ['nullable', 'numeric', 'min:0'],
                'passengers.*.fee_amount' => ['nullable', 'numeric', 'min:0'],
                'passengers.*.total_amount' => ['nullable', 'numeric', 'min:0'],
                'passengers.*.details' => ['nullable', 'string'],
                'payment_rows' => ['nullable', 'array', 'max:20'],
                // TASK77_STALE_PAYMENT_GUARD_V1
                'payment_delete_ids' => ['sometimes', 'array', 'max:20'],
                'payment_delete_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
                // FINANCIAL_PAYMENT_ID_VALIDATION_V1
                'payment_rows.*.id' => ['sometimes', 'integer', 'min:1'],
                'payment_rows.*.method' => ['required', Rule::in([
                    'Cash',
                    'Bank Transfer',
                    'ANNA Bank',
                    'Brightsun Bank',
                    'Company to Company Bank Transfer',
                    'Lloyd Bank',
                    'Pakistan Bank Account',
                    'Revolut Bank',
                    'Rothak International - Alfalah Bank',
                    'Skylords Barclays Bank',
                    'Credit Card',
                    'Debit Card',
                    'Card Machine',
                    'Stripe',
                    'Square',
                    'Other',
                    'Card',
                ])],
                'payment_rows.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
                'payment_rows.*.manual_bank_charge' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
                'payment_rows.*.payment_date' => ['required', 'date'],
                'payment_rows.*.reference_note' => ['nullable', 'string', 'max:255'],
                'payment_rows.*.card_holder_name' => ['nullable', 'string', 'max:120'],
                'payment_rows.*.card_number' => ['nullable', 'string', 'max:30'],
                'payment_rows.*.card_last4' => ['nullable', 'string', 'max:4'],
                'payment_rows.*.card_expiry_month' => ['nullable', 'integer', 'between:1,12'],
                'payment_rows.*.card_expiry_year' => ['nullable', 'integer', 'between:2020,2200'],
                'payment_rows.*.payment_reference' => ['nullable', 'string', 'max:255'],
                'payment_rows.*.transaction_head_id' => ['nullable', 'integer', Rule::exists('finance_transaction_heads', 'id')],
                'payment_rows.*.bank_book_sync_key' => ['nullable', 'uuid'],
                'payment_rows.*.finance_journal_entry_id' => ['nullable', 'integer', Rule::exists('finance_journal_entries', 'id')],
            ],
            'tasks' => [
                'title' => [$sometimes, 'string', 'max:160'],
                'related_to' => ['nullable', 'string', 'max:120'],
                'assignee' => ['nullable', 'string', 'max:80'],
                'due_date' => [$sometimes, 'date'],
                'priority' => [$sometimes, Rule::in(['Low', 'Medium', 'High'])],
                'status' => [$sometimes, Rule::in(['Open', 'In Progress', 'Done'])],
            ],
            'payments' => [
                'invoice_no' => ['nullable', 'string', 'max:40'],
                'customer_name' => [$sometimes, 'string', 'max:120'],
                'booking_no' => [$sometimes, 'string', 'max:40', Rule::exists('bookings', 'booking_no')],
                'amount' => [$sometimes, 'numeric', 'min:0'],
                'customer_phone' => ['nullable', 'string', 'max:80'],
                'customer_email' => ['nullable', 'email', 'max:160'],
                'customer_address' => ['nullable', 'string', 'max:180'],
                'customer_city' => ['nullable', 'string', 'max:120'],
                'passport_no' => [$sometimes, 'string', 'max:80'],
                'airline_confirmation' => ['nullable', 'string', 'max:80'],
                'agent_name' => ['nullable', 'string', 'max:120'],
                'departure_airport' => ['nullable', 'string', 'max:120'],
                'destination_airport' => ['nullable', 'string', 'max:120'],
                'departure_date' => ['nullable', 'date'],
                'return_date' => ['nullable', 'date'],
                'cabin_class' => ['nullable', 'string', 'max:80'],
                'flight_type' => ['nullable', 'string', 'max:80'],
                'airline' => ['nullable', 'string', 'max:120'],
                'passenger_rows' => ['nullable', 'string'],
                'booking_fee' => ['nullable', 'numeric', 'min:0'],
                'amount_paid' => ['nullable', 'numeric', 'min:0'],
                'due_date' => ['nullable', 'date'],
                'method' => [$sometimes, Rule::in(['Cash', 'Bank', 'Card', 'Online', 'Bank Transfer', 'Credit Card', 'Debit Card', 'American Express'])],
                'status' => [$sometimes, Rule::in(['Paid', 'Pending', 'Refunded'])],
                'payment_date' => [$sometimes, 'date'],
            ],
            'visa-cases' => [
                'customer_name' => ['nullable', 'string', 'max:120'],
                'documents' => ['nullable', 'string'],
                'status' => [$sometimes, Rule::in(['Documents Pending', 'Submitted', 'Interview Scheduled', 'Approved', 'Rejected', 'On Hold'])],
                'interview_date' => ['nullable', 'date'],
                'notes' => ['nullable', 'string'],
            ],
            'commissions' => [
                'agent_name' => [$sometimes, 'string', 'max:120'],
                'booking_no' => ['nullable', 'string', 'max:80'],
                'agent_commission' => ['nullable', 'numeric', 'min:0'],
                'booking_commission' => ['nullable', 'numeric', 'min:0'],
                'monthly_earnings' => ['nullable', 'numeric', 'min:0'],
                'incentives' => ['nullable', 'numeric', 'min:0'],
                'commission_month' => [$sometimes, 'string', 'max:20'],
                'status' => [$sometimes, Rule::in(['Pending', 'Approved', 'Paid'])],
                'notes' => ['nullable', 'string'],
            ],
        };

        return $request->validate($rules);
    }

    private function authorizeResource(Request $request, string $resource, string $action): void
    {
        if (RbacService::can($request->user()?->role, $resource, $action)) {
            return;
        }

        abort(403, 'You do not have permission to perform this CRM action.');
    }

    private function authorizeLeadAccess(Request $request, int $leadId): void
    {
        if ($request->user()?->canViewAllInquiries()) {
            return;
        }

        $user = $request->user();
        abort_unless(DB::table('crm_leads')->where('id', $leadId)
            ->where('assigned_agent_id', $user->id)
            ->exists(), 403, 'This lead is not assigned to you.');
    }

    private function userCanViewAllBookings(Request $request): bool
    {
        return in_array(RbacService::normalizeRole($request->user()?->role), ['Super Admin', 'Admin', 'Finance', 'Finance Team'], true);
    }

    private function scopeBookingsForUser($query, Request $request, string $alias = 'bookings'): void
    {
        if ($this->userCanViewAllBookings($request) || RbacService::normalizeRole($request->user()?->role) !== 'Agent') {
            return;
        }

        $user = $request->user();
        $table = $alias === 'bookings' ? 'bookings' : trim($alias, '`');
        $query->where(function ($owned) use ($user, $alias, $table): void {
            // JOHN_RR1030_SHARED_VIEW_V1
            if ((int) ($user?->id ?? 0) === 3) {
                $owned->orWhere(function ($shared) use ($alias): void {
                    $shared
                        ->where($alias.'.id', 33)
                        ->where($alias.'.booking_no', 'RR-1030');
                });
            }

            if (Schema::hasColumn($table, 'agent_name')) {
                $owned->orWhere($alias.'.agent_name', $user?->name);
            }
            foreach (['agent_id', 'created_by', 'created_by_id', 'user_id', 'assigned_to'] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $owned->orWhere($alias.'.'.$column, $user?->id);
                }
            }
            if (Schema::hasColumn($table, 'lead_id')) {
                $owned->orWhereExists(function ($lead) use ($user, $alias): void {
                    $lead->selectRaw('1')
                        ->from('crm_leads')
                        ->whereColumn('crm_leads.id', $alias.'.lead_id')
                        ->where('crm_leads.assigned_agent_id', $user?->id);
                });
            }
        });
    }

    private function filterAgentBookingRecords(Collection $records, Request $request): Collection
    {
        if (
            $this->userCanViewAllBookings($request)
            || RbacService::normalizeRole(
                $request->user()?->role
            ) !== 'Agent'
        ) {
            return $records->values();
        }

        // AGENT_PANEL_BATCH_OWNERSHIP_V1_20261008
        $user = $request->user();

        $leadIds =
            $records
                ->map(
                    function ($record): int {
                        $row =
                            (array) $record;

                        return (int) (
                            $row['lead_id']
                            ?? 0
                        );
                    }
                )
                ->filter()
                ->unique()
                ->values();

        $ownedLeadIds =
            $leadIds->isEmpty()
                ? collect()
                : DB::table('crm_leads')
                    ->whereIn(
                        'id',
                        $leadIds
                    )
                    ->where(
                        'assigned_agent_id',
                        $user?->id
                    )
                    ->pluck('id')
                    ->map(
                        fn ($id): int =>
                            (int) $id
                    )
                    ->flip();

        return $records
            ->filter(
                function ($record) use (
                    $user,
                    $ownedLeadIds
                ): bool {
                    $row =
                        (array) $record;

                    if (
                        isset($row['agent_name'])
                        && (string) $row['agent_name']
                            === (string) ($user?->name ?? '')
                    ) {
                        return true;
                    }

                    foreach (
                        [
                            'agent_id',
                            'created_by',
                            'created_by_id',
                            'user_id',
                            'assigned_to',
                        ]
                        as $column
                    ) {
                        if (
                            isset($row[$column])
                            && (int) $row[$column]
                                === (int) ($user?->id ?? 0)
                        ) {
                            return true;
                        }
                    }

                    $leadId =
                        (int) (
                            $row['lead_id']
                            ?? 0
                        );

                    if (
                        $leadId > 0
                        && $ownedLeadIds->has(
                            $leadId
                        )
                    ) {
                        return true;
                    }


                if (
                    (int) ($user?->id ?? 0) === 3
                    && (int) ($row['id'] ?? 0) === 33
                    && (string) ($row['booking_no'] ?? '')
                        === 'RR-1030'
                ) {
                    return true;
                }

                    return false;
                }
            )
            ->values();
    }

    private function filterAgentPaymentRecords(Collection $records, Request $request): Collection
    {
        if (
            $this->userCanViewAllBookings($request)
            || RbacService::normalizeRole(
                $request->user()?->role
            ) !== 'Agent'
        ) {
            return $records->values();
        }

        // AGENT_PANEL_BATCH_OWNERSHIP_V1_20261008
        $user = $request->user();

        $leadIds =
            $records
                ->map(
                    function ($record): int {
                        $row =
                            (array) $record;

                        return (int) (
                            $row['lead_id']
                            ?? 0
                        );
                    }
                )
                ->filter()
                ->unique()
                ->values();

        $ownedLeadIds =
            $leadIds->isEmpty()
                ? collect()
                : DB::table('crm_leads')
                    ->whereIn(
                        'id',
                        $leadIds
                    )
                    ->where(
                        'assigned_agent_id',
                        $user?->id
                    )
                    ->pluck('id')
                    ->map(
                        fn ($id): int =>
                            (int) $id
                    )
                    ->flip();

        return $records
            ->filter(
                function ($record) use (
                    $user,
                    $ownedLeadIds
                ): bool {
                    $row =
                        (array) $record;

                    if (
                        isset($row['agent_name'])
                        && (string) $row['agent_name']
                            === (string) ($user?->name ?? '')
                    ) {
                        return true;
                    }

                    foreach (
                        [
                            'agent_id',
                            'created_by',
                            'created_by_id',
                            'user_id',
                            'assigned_to',
                        ]
                        as $column
                    ) {
                        if (
                            isset($row[$column])
                            && (int) $row[$column]
                                === (int) ($user?->id ?? 0)
                        ) {
                            return true;
                        }
                    }

                    $leadId =
                        (int) (
                            $row['lead_id']
                            ?? 0
                        );

                    if (
                        $leadId > 0
                        && $ownedLeadIds->has(
                            $leadId
                        )
                    ) {
                        return true;
                    }


                if (
                    (int) ($user?->id ?? 0) === 3
                    && (
                        (int) ($row['booking_id'] ?? 0) === 33
                        || strcasecmp(
                            trim(
                                (string) (
                                    $row['booking_no']
                                    ?? ''
                                )
                            ),
                            'RR-1030'
                        ) === 0
                    )
                ) {
                    return true;
                }

                    return false;
                }
            )
            ->values();
    }

    private function authorizeBookingAccess(Request $request, int $bookingId): void
    {
        if ($this->userCanViewAllBookings($request) || RbacService::normalizeRole($request->user()?->role) !== 'Agent') {
            return;
        }

        $booking = DB::table('bookings')->where('id', $bookingId)->first();
        abort_unless($booking && $this->bookingRecordBelongsToUser((array) $booking, $request), 403, 'This booking belongs to another agent.');
    }

    private function bookingRecordBelongsToUser(array $booking, Request $request): bool
    {
        $user = $request->user();
        if (! $user) return false;

        // JOHN_RR1030_FULL_ACCESS_V1
        if (
            (int) $user->id === 3
            && (int) ($booking['id'] ?? 0) === 33
            && (string) ($booking['booking_no'] ?? '') === 'RR-1030'
        ) {
            return true;
        }

        if (isset($booking['agent_name']) && (string) $booking['agent_name'] === (string) $user->name) return true;
        foreach (['agent_id', 'created_by', 'created_by_id', 'user_id', 'assigned_to'] as $column) {
            if (isset($booking[$column]) && (int) $booking[$column] === (int) $user->id) return true;
        }

        if (! empty($booking['lead_id'])) {
            return DB::table('crm_leads')
                ->where('id', $booking['lead_id'])
                ->where('assigned_agent_id', $user->id)
                ->exists();
        }

        return false;
    }

    // BOOKING_CREATED_BY_V1_20260819
    private function applyAuthenticatedBookingCreator(
        array $data,
        Request $request
    ): array {
        $user = $request->user();

        if (! $user) {
            return $data;
        }

        if (Schema::hasColumn('bookings', 'created_by_user_id')) {
            $data['created_by_user_id'] = (int) $user->id;
        }

        if (Schema::hasColumn('bookings', 'created_by_name')) {
            $data['created_by_name'] = trim(
                (string) ($user->name ?: "User #{$user->id}")
            );
        }

        if (Schema::hasColumn('bookings', 'created_by_role')) {
            $data['created_by_role'] = trim(
                (string) ($user->role ?: 'Staff')
            );
        }

        return $data;
    }

    private function applyAuthenticatedBookingOwner(array $data, Request $request, bool $forceForAgent = true): array
    {
        if (RbacService::normalizeRole($request->user()?->role) !== 'Agent') {
            return $data;
        }

        if (Schema::hasColumn('bookings', 'agent_name') && ($forceForAgent || array_key_exists('agent_name', $data))) {
            $data['agent_name'] = $request->user()?->name;
        }
        foreach (['agent_id', 'created_by', 'created_by_id', 'user_id'] as $column) {
            if (Schema::hasColumn('bookings', $column)) {
                $data[$column] = $request->user()?->id;
            }
        }

        return $data;
    }

    private function normalizeRelationships(
        string $resource,
        array $data,
        ?array $passengerRows = null,
        bool $partial = false
    ): array {
        return match ($resource) {
            'bookings' => $this->normalizeBooking(
                $data,
                $passengerRows,
                $partial
            ),
            'tasks' => $this->normalizeTask($data),
            'payments' => $this->normalizePayment($data),
            'visa-cases' => $this->normalizeVisaCase($data),
            'commissions' => $this->normalizeCommission($data),
            default => $data,
        };
    }

    private function hydratePaymentRequest(Request $request, string $resource): void
    {
        if ($resource !== 'payments' || blank($request->input('booking_no'))) {
            return;
        }

        $booking = DB::table('bookings')->where('booking_no', $request->input('booking_no'))->first();
        if (! $booking) {
            return;
        }

        $provided = array_filter(
            $request->all(),
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );

        $request->merge(array_replace($this->paymentDataFromBooking((array) $booking), $provided));
    }

    private function enrichPaymentRecords(Collection $payments): Collection
    {
        $bookingIds = $payments->pluck('booking_id')->filter()->unique()->values();
        $bookingNumbers = $payments->pluck('booking_no')->filter()->unique()->values();
        $customerIds = $payments->pluck('customer_id')->filter()->unique()->values();

        $bookings = DB::table('bookings')
            ->whereIn('id', $bookingIds)
            ->orWhereIn('booking_no', $bookingNumbers)
            ->get();

        // CRM_PAYMENT_ENRICH_BATCH_V2_20261008
        $passengerRows =
            Schema::hasTable(
                'booking_passengers'
            )
                ? DB::table(
                    'booking_passengers'
                )
                    ->whereIn(
                        'booking_id',
                        $bookings
                            ->pluck('id')
                            ->filter()
                    )
                    ->orderBy('id')
                    ->get()
                    ->groupBy(
                        'booking_id'
                    )
                : collect();

        $bookings =
            $bookings->map(
                function (
                    object $booking
                ) use (
                    $passengerRows
                ): object {
                    $bookingId =
                        (int) $booking->id;

                    $rows =
                        $passengerRows
                            ->get(
                                $bookingId,
                                collect()
                            )
                            ->map(
                                fn (
                                    object $row
                                ): array =>
                                    $this
                                        ->safePassengerRow(
                                            (array) $row
                                        )
                            )
                            ->all();

                    return (object)
                        $this
                            ->appendBookingPassengers(
                                (array) $booking,
                                $rows
                            );
                }
            );

        $bookingsById = $bookings->keyBy('id');
        $bookingsByNumber = $bookings->keyBy('booking_no');

        $bookingCustomerIds = $bookings->pluck('customer_id')->filter();
        $customers = DB::table('crm_customers')
            ->whereIn('id', $customerIds->merge($bookingCustomerIds)->unique())
            ->get()
            ->keyBy('id');

        // CUSTOM_SERVICES_INVOICE_HOTELS_V1
        $hotelRowsByBooking = collect();

        if (Schema::hasTable('booking_hotels') && $bookings->isNotEmpty()) {
            $hotelRowsByBooking = DB::table('booking_hotels')
                ->whereIn('booking_id', $bookings->pluck('id')->all())
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get([
                    'booking_id',
                    'hotel_name',
                    'hotel_country',
                    'hotel_city',
                    'hotel_check_in_date',
                    'hotel_check_out_date',
                    'hotel_nights',
                    'hotel_rooms',
                    'hotel_room_type',
                    'hotel_meal_plan',
                    'lead_guest_name',
                    'hotel_confirmation_no',
                    'hotel_voucher_no',
                    'hotel_total_amount',
                ])
                ->groupBy('booking_id')
                ->map(fn ($rows) => $rows
                    ->map(fn ($row) => (array) $row)
                    ->values()
                    ->all());
        }

        return $payments->map(function (object $payment) use ($bookingsById, $bookingsByNumber, $customers, $hotelRowsByBooking): array {
            $paymentData = (array) $payment;
            $booking = $bookingsById->get($payment->booking_id)
                ?? $bookingsByNumber->get($payment->booking_no);
            $bookingData = $booking ? (array) $booking : [];
            $bookingArchived = $booking && (
                filled($booking->deleted_at ?? null)
                || filled($booking->archived_at ?? null)
                || in_array(strtolower((string) ($booking->status ?? '')), ['draft', 'deleted', 'archived'], true)
            );
            $customerId = $payment->customer_id ?? ($booking->customer_id ?? null);
            $customer = $customerId ? $customers->get($customerId) : null;
            $customerData = $customer ? [
                'customer_name' => $customer->name,
                'customer_phone' => $customer->phone,
                'customer_email' => $customer->email,
                'customer_city' => $customer->city,
                'passport_no' => $customer->passport_no,
            ] : [];
            $storedPaymentData = array_filter(
                $paymentData,
                static fn (mixed $value): bool => $value !== null && $value !== ''
            );

            // MULTI_SERVICE_INVOICE_PRICING_V2
            $pricingPreview = $booking
                && str_contains(
                    (string) ($bookingData['services'] ?? ''),
                    ','
                )
                    ? $this->bookingPriceDetails($bookingData)
                    : null;

            return array_replace(
                $customerData,
                $bookingData,
                $booking ? $this->paymentDataFromBooking($bookingData) : [],
                $storedPaymentData,

                // JOHN_PNR_LIVE_INVOICE_V1
                // PNR information always comes from the current booking so
                // booking edits immediately appear on the next invoice view.
                $booking ? [
                    'pnr' => $bookingData['pnr']
                        ?? $bookingData['airline_confirmation']
                        ?? null,
                    'gds' => $bookingData['gds'] ?? null,
                    'pnr_expiry' => $bookingData['pnr_expiry'] ?? null,
                    'fare_expiry' => $bookingData['fare_expiry'] ?? null,
                    'pnr_details' => $bookingData['pnr_details'] ?? null,
                ] : [],

                $booking ? [
                    'additional_hotels' => $hotelRowsByBooking->get(
                        $booking->id,
                        []
                    ),
                ] : [],
                $booking ? [
                    'booking_grand_total' =>
                        $pricingPreview['total']
                        ?? $this->bookingSaleTotal($bookingData),
                    'booking_price_breakdown' =>
                        $pricingPreview,
                ] : [],
                ['id' => $payment->id, 'booking_archived' => $bookingArchived]
            );
        });
    }

    private function paymentDataFromBooking(array $booking): array
    {
        if (! isset($booking['passengers']) && ! empty($booking['id']) && Schema::hasTable('booking_passengers')) {
            $booking = $this->enrichBookingRecord($booking);
        }
        $passengerName = trim(implode(' ', array_filter([
            $booking['passenger_title'] ?? null,
            $booking['passenger_first_name'] ?? null,
            $booking['passenger_middle_name'] ?? null,
            $booking['passenger_surname'] ?? null,
        ])));
        $passengerRows = trim((string) ($booking['passenger_rows'] ?? ''));
        if (($booking['passengers'] ?? []) !== []) {
            $passengerRows = $this->passengerRowsText(array_map(fn (array $row): array => [
                'title' => $row['title'] ?? null,
                'first_name' => $row['first_name'] ?? null,
                'middle_name' => $row['middle_name'] ?? null,
                'surname' => $row['surname'] ?? null,
                'total_amount' => $row['total_amount'] ?? 0,
            ], $booking['passengers']));
        }
        if ($passengerRows === '' && $passengerName !== '') {
            $passengerRows = $passengerName.'|'.number_format((float) ($booking['passenger_total'] ?? $booking['sale_price'] ?? 0), 2, '.', '');
        }

        return [
            'booking_no' => $booking['booking_no'] ?? null,
            'customer_name' => $booking['customer_name'] ?? null,
            'customer_phone' => $booking['customer_phone'] ?? $booking['phone_no'] ?? null,
            'customer_email' => $booking['customer_email'] ?? null,
            'customer_address' => $booking['customer_address'] ?? null,
            'customer_city' => trim(implode(' ', array_filter([$booking['customer_city'] ?? null, $booking['postal_code'] ?? null]))),
            'airline_confirmation' => $booking['airline_confirmation'] ?? $booking['pnr'] ?? null,
            'agent_name' => $booking['agent_name'] ?? null,
            'departure_airport' => $booking['departure_airport'] ?? null,
            'destination_airport' => $booking['destination_airport'] ?? null,
            'departure_date' => $booking['departure_date'] ?? null,
            'return_date' => $booking['return_date'] ?? null,
            'cabin_class' => $booking['cabin_class'] ?? null,
            'flight_type' => $booking['flight_type'] ?? null,
            'airline' => $booking['airline'] ?? null,
            'passenger_rows' => $passengerRows ?: null,
            'amount' => $this->bookingSaleTotal($booking),
            'booking_fee' => $booking['passenger_fee'] ?? 0,
            'amount_paid' => $booking['paid_amount'] ?? 0,
            'due_date' => $booking['due_date'] ?? null,
            'method' => $booking['receipt_mode'] ?? null,
            'payment_date' => now('Asia/Karachi')->toDateString(),
        ];
    }

    private function sanitizeBookingServicePayload(Request $request): void
    {
        if (! $request->has('services')) {
            return;
        }

        $services = collect(explode(',', strtolower((string) $request->input('services', ''))))
            ->map(fn (string $service): string => trim($service))
            ->filter();
        $hasService = fn (string $service): bool => $services->contains(strtolower($service));
        $hasFlight = $hasService('flight');
        $hasVisa = $hasService('visa');
        $hasHotel = $hasService('hotel');
        $hasTransportation = $hasService('transportation') || $hasService('transport');
        $hasOthers =
            $hasService('others')
            || $hasService('other');

        if (
            $hasOthers
            && ! $hasFlight
            && ! $hasVisa
            && ! $hasHotel
            && ! $hasTransportation
        ) {
            $request->merge([
                'passengers' => [],
                'additional_hotels' => [],
                'passenger_title' => null,
                'passenger_first_name' => null,
                'passenger_middle_name' => null,
                'passenger_surname' => null,
                'passenger_dob' => null,
                'passenger_type' => null,
                'passenger_flight_total' => null,
                'passenger_hotel_total' => null,
                'passenger_cab_total' => null,
                'passenger_fee' => null,
                'passenger_total' => null,
                'passenger_rows' => null,
            ]);
        }

        foreach ($this->bookingServiceFieldGroups() as $service => $fields) {
            $selected = match ($service) {
                'flight' => $hasFlight,
                'visa' => $hasVisa,
                'hotel' => $hasHotel,
                'transportation' => $hasTransportation,
            };

            if ($selected) {
                continue;
            }

            $request->merge(array_fill_keys($fields, null));
        }
    }

    private function bookingServiceFieldGroups(): array
    {
        return [
            'flight' => [
                'departure_date', 'return_date', 'flight_supplier', 'supplier_agent', 'supplier_reference',
                'departure_airport', 'destination_airport', 'via', 'flight_type', 'cabin_class', 'airline',
                'airline_confirmation', 'pnr', 'gds', 'pnr_expiry', 'fare_expiry', 'pnr_details', 'ticket_cost',
                'supplier_payable', 'basic_cost', 'tax_cost', 'apc_cost', 'safi_cost', 'additional_expenses',
                'bank_fee', 'card_fee', 'apc_payable', 'misc_fee',
            ],
            'visa' => [
                'visa_destination_country', 'visa_type', 'visa_applicants', 'visa_purpose', 'visa_entry_type',
                'visa_validity', 'visa_expected_travel_date', 'visa_documents_submission_date', 'visa_processing_type',
                'visa_fee_embassy', 'visa_service_charge', 'visa_other_charge', 'visa_total_amount',
                'visa_supplier_payable', 'visa_basic_cost', 'visa_tax_cost', 'visa_apc_cost', 'visa_safi_cost',
                'visa_supplier', 'visa_supplier_agent', 'visa_supplier_reference',
                'visa_appointment_date', 'visa_submission_date',
                'visa_decision_date', 'visa_passport_collection_date',
            ],
            'hotel' => [
                'hotel_name', 'hotel_country', 'hotel_city', 'hotel_check_in_date', 'hotel_check_out_date',
                'hotel_nights', 'hotel_rooms', 'hotel_room_type', 'hotel_meal_plan', 'hotel_guest_type',
                'lead_guest_name', 'lead_guest_email', 'lead_guest_mobile', 'hotel_supplier', 'hotel_supplier_agent',
                'hotel_supplier_reference', 'hotel_confirmation_no', 'hotel_voucher_no', 'hotel_room_charges',
                'hotel_tax', 'hotel_service_charge', 'hotel_other_charges', 'hotel_total_amount',
            ],
            'transportation' => [
                'transport_pickup_location', 'transport_dropoff_location', 'transport_pickup_date',
                'transport_pickup_time', 'transport_vehicle_type', 'transport_passenger_count', 'transport_supplier',
                'transport_supplier_reference', 'transport_cost', 'transport_service_charge', 'transport_total_amount',
                'transport_notes',
            ],
        ];
    }

    private function normalizeBooking(
        array $data,
        ?array $passengerRows = null,
        bool $partial = false
    ): array {
        $passengers = $passengerRows !== null ? $this->sanitizeBookingPassengers($passengerRows) : null;
        if ($passengers !== null && $passengers !== []) {
            $first = $passengers[0];
            $data['passenger_title'] = $first['title'];
            $data['passenger_first_name'] = $first['first_name'];
            $data['passenger_middle_name'] = $first['middle_name'];
            $data['passenger_surname'] = $first['surname'];
            $data['passenger_dob'] = $first['dob'];
            $data['passenger_type'] = $first['passenger_type'];
            $data['passenger_flight_total'] = $first['flight_amount'];
            $data['passenger_hotel_total'] = $first['hotel_amount'];
            $data['passenger_cab_total'] = $first['cab_amount'];
            $data['passenger_fee'] = $first['fee_amount'];
            $data['passenger_total'] = $first['total_amount'];
            $data['passenger_rows'] = $this->passengerRowsText($passengers);
            $data['pax'] = count($passengers);
            $data['sale_price'] = array_sum(array_map(fn (array $row): float => (float) $row['total_amount'], $passengers));
            $data['total_amount'] = $data['sale_price'];
        }

        $bookingServices = collect(explode(',', strtolower((string) ($data['services'] ?? ''))))
            ->map(fn (string $service): string => trim($service))
            ->filter();
        $hasService = fn (string $service): bool => $bookingServices->contains(strtolower($service));
        $hasVisa = $hasService('visa');
        $hasHotel = $hasService('hotel');
        $hasTransportation = $hasService('transportation') || $hasService('transport');
        $hasOthers =
            $hasService('others')
            || $hasService('other');

        foreach ([
            ['selected' => $hasVisa, 'fields' => $this->bookingServiceFieldGroups()['visa']],
            ['selected' => $hasHotel, 'fields' => $this->bookingServiceFieldGroups()['hotel']],
            ['selected' => $hasTransportation, 'fields' => $this->bookingServiceFieldGroups()['transportation']],
        ] as $serviceFieldGroup) {
            if ($serviceFieldGroup['selected']) {
                continue;
            }

            foreach ($serviceFieldGroup['fields'] as $field) {
                if (array_key_exists($field, $data)) {
                    $data[$field] = null;
                }
            }
        }

        if (
            (! $partial || array_key_exists('booking_no', $data))
            && blank($data['booking_no'] ?? null)
        ) {
            $data['booking_no'] = $this->nextBookingNumber();
        }

        if (
            (! $partial || array_key_exists('customer_name', $data))
            && blank($data['customer_name'] ?? null)
        ) {
            $data['customer_name'] = 'Walk-in Customer';
        }

        if (
            (! $partial || array_key_exists('package_title', $data))
            && blank($data['package_title'] ?? null)
        ) {
            $data['package_title'] = $data['airline']
                ?? $data['hotel_name']
                ?? $data['visa_type']
                ?? $data['services']
                ?? 'Travel Service';
        }

        if (
            (! $partial || array_key_exists('destination', $data))
            && blank($data['destination'] ?? null)
        ) {
            $data['destination'] = $data['destination_airport']
                ?? $data['visa_destination_country']
                ?? $data['hotel_city']
                ?? $data['transport_dropoff_location']
                ?? 'Travel';
        }

        if (
            ! $partial
            || array_key_exists('booking_date', $data)
        ) {
            $data['booking_date'] =
                blank($data['booking_date'] ?? null)
                    ? now()->toDateString()
                    : $data['booking_date'];
        }

        if (
            ! $partial
            || array_key_exists('departure_date', $data)
        ) {
            $data['departure_date'] =
                blank($data['departure_date'] ?? null)
                    ? ($data['booking_date'] ?? now()->toDateString())
                    : $data['departure_date'];
        }
        if (
            (
                ! $partial
                || array_key_exists('flight_type', $data)
                || array_key_exists('return_date', $data)
            )
            && blank($data['flight_type'] ?? null)
        ) {
            $data['flight_type'] =
                blank($data['return_date'] ?? null)
                    ? 'One Way'
                    : 'Return';
        }
        if (in_array(strtolower((string) ($data['flight_type'] ?? '')), ['one way', 'one-way', 'oneway'], true)) {
            $data['return_date'] = null;
        }
        if (
            ! $partial
            || array_key_exists('pax', $data)
        ) {
            $data['pax'] =
                blank($data['pax'] ?? null)
                    ? 1
                    : $data['pax'];
        }

        if (
            ! $partial
            || array_key_exists('status', $data)
        ) {
            $data['status'] =
                blank($data['status'] ?? null)
                    ? 'Inquiry'
                    : $data['status'];
        }

        foreach ([
            'total_amount',
            'paid_amount',
            'ticket_cost',
            'supplier_payable',
            'basic_cost',
            'tax_cost',
            'apc_cost',
            'safi_cost',
            'additional_expenses',
            'bank_fee',
            'card_fee',
            'apc_payable',
            'misc_fee',
            'sale_price',
            'passenger_flight_total',
            'passenger_hotel_total',
            'passenger_cab_total',
            'passenger_fee',
            'passenger_total',
        ] as $moneyField) {
            if (
                (! $partial || array_key_exists($moneyField, $data))
                && blank($data[$moneyField] ?? null)
            ) {
                $data[$moneyField] = 0;
            }
        }

        $selectedServiceMoneyFields = [];
        if ($hasVisa) {
            $selectedServiceMoneyFields = array_merge($selectedServiceMoneyFields, ['visa_fee_embassy', 'visa_service_charge', 'visa_other_charge', 'visa_total_amount', 'visa_supplier_payable', 'visa_basic_cost', 'visa_tax_cost', 'visa_apc_cost', 'visa_safi_cost']);
        }
        if ($hasHotel) {
            $selectedServiceMoneyFields = array_merge($selectedServiceMoneyFields, ['hotel_room_charges', 'hotel_tax', 'hotel_service_charge', 'hotel_other_charges', 'hotel_total_amount']);
        }
        if ($hasTransportation) {
            $selectedServiceMoneyFields = array_merge($selectedServiceMoneyFields, ['transport_cost', 'transport_service_charge', 'transport_total_amount']);
        }

        foreach ($selectedServiceMoneyFields as $moneyField) {
            if (
                (! $partial || array_key_exists($moneyField, $data))
                && blank($data[$moneyField] ?? null)
            ) {
                $data[$moneyField] = 0;
            }
        }

        if ($hasOthers) {
            $otherTotal =
                round(
                    (float) ($data['total_amount'] ?? 0),
                    2
                );

            if ($otherTotal > 0) {
                $data['total_amount'] = $otherTotal;
                $data['sale_price'] = $otherTotal;
                $data['passenger_total'] = 0;
            }
        }

        $serviceTotal = $this->bookingSaleTotal($data);
        if ($serviceTotal > 0 && (float) ($data['sale_price'] ?? 0) <= 0) {
            $data['sale_price'] = $serviceTotal;
        }
        if ($serviceTotal > 0 && (float) ($data['total_amount'] ?? 0) <= 0) {
            $data['total_amount'] = $serviceTotal;
        }
        if ($serviceTotal > 0 && (float) ($data['passenger_total'] ?? 0) <= 0 && ($passengers === null || count($passengers) <= 1)) {
            $data['passenger_total'] = $serviceTotal;
        }
        if (array_key_exists('customer_name', $data) && Schema::hasColumn('bookings', 'customer_id')) {
            $data['customer_id'] = $this->upsertBookingCustomer($data);
        }

        if (array_key_exists('package_title', $data) && Schema::hasColumn('bookings', 'package_id')) {
            $data['package_id'] = DB::table('travel_packages')->where('title', $data['package_title'])->value('id');
        }

        return $data;
    }

    private function syncBookingPassengers(array $booking, array $rows): void
    {
        if (! Schema::hasTable('booking_passengers') || empty($booking['id'])) {
            return;
        }

        $safeRows = $this->sanitizeBookingPassengers($rows);
        DB::table('booking_passengers')->where('booking_id', $booking['id'])->delete();
        $now = now();

        foreach ($safeRows as $row) {
            DB::table('booking_passengers')->insert([
                ...$row,
                'booking_id' => $booking['id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    // BOOKING_MULTIPLE_HOTELS_V1
    private function syncBookingHotels(array $booking, array $rows): void
    {
        if (! Schema::hasTable('booking_hotels') || empty($booking['id'])) {
            return;
        }

        $bookingId = (int) $booking['id'];

        DB::table('booking_hotels')
            ->where('booking_id', $bookingId)
            ->delete();

        $now = now();

        foreach (array_values($rows) as $index => $row) {
            $row = (array) $row;

            if (blank($row['hotel_name'] ?? null)) {
                continue;
            }

            DB::table('booking_hotels')->insert([
                'booking_id' => $bookingId,
                'sort_order' => $index + 2,
                'hotel_name' => $this->nullableString($row['hotel_name'] ?? null, 180),
                'hotel_country' => $this->nullableString($row['hotel_country'] ?? null, 120),
                'hotel_city' => $this->nullableString($row['hotel_city'] ?? null, 120),
                'hotel_check_in_date' => blank($row['hotel_check_in_date'] ?? null) ? null : $row['hotel_check_in_date'],
                'hotel_check_out_date' => blank($row['hotel_check_out_date'] ?? null) ? null : $row['hotel_check_out_date'],
                'hotel_nights' => filled($row['hotel_nights'] ?? null) ? (int) $row['hotel_nights'] : null,
                'hotel_rooms' => max(1, (int) ($row['hotel_rooms'] ?? 1)),
                'hotel_room_type' => $this->nullableString($row['hotel_room_type'] ?? null, 120),
                'hotel_meal_plan' => $this->nullableString($row['hotel_meal_plan'] ?? null, 120),
                'hotel_guest_type' => $this->nullableString($row['hotel_guest_type'] ?? null, 120),
                'lead_guest_name' => $this->nullableString($row['lead_guest_name'] ?? null, 160),
                'lead_guest_email' => $this->nullableString($row['lead_guest_email'] ?? null, 180),
                'lead_guest_mobile' => $this->nullableString($row['lead_guest_mobile'] ?? null, 80),
                'hotel_supplier' => $this->nullableString($row['hotel_supplier'] ?? null, 180),
                'hotel_supplier_agent' => $this->nullableString($row['hotel_supplier_agent'] ?? null, 160),
                'hotel_supplier_reference' => $this->nullableString($row['hotel_supplier_reference'] ?? null, 160),
                'hotel_confirmation_no' => $this->nullableString($row['hotel_confirmation_no'] ?? null, 160),
                'hotel_voucher_no' => $this->nullableString($row['hotel_voucher_no'] ?? null, 160),
                'hotel_room_charges' => round((float) ($row['hotel_room_charges'] ?? 0), 2),
                'hotel_tax' => round((float) ($row['hotel_tax'] ?? 0), 2),
                'hotel_service_charge' => round((float) ($row['hotel_service_charge'] ?? 0), 2),
                'hotel_other_charges' => round((float) ($row['hotel_other_charges'] ?? 0), 2),
                'hotel_total_amount' => round((float) ($row['hotel_total_amount'] ?? 0), 2),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function bookingHotelRows(int $bookingId): array
    {
        if (! Schema::hasTable('booking_hotels')) {
            return [];
        }

        return DB::table('booking_hotels')
            ->where('booking_id', $bookingId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    private function appendBookingHotels(array $booking): array
    {
        $booking['additional_hotels'] = empty($booking['id'])
            ? []
            : $this->bookingHotelRows((int) $booking['id']);

        return $booking;
    }

    private function sanitizeBookingPassengers(array $rows): array
    {
        $safeRows = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $title = $this->cleanPassengerTitle($row['title'] ?? null);
            $nameParts = [
                $title,
                $row['first_name'] ?? null,
                $row['middle_name'] ?? null,
                $row['surname'] ?? null,
            ];
            $hasName = trim(implode(' ', array_filter($nameParts))) !== '';
            $hasAmounts = collect(['flight_amount', 'hotel_amount', 'cab_amount', 'fee_amount', 'total_amount'])
                ->contains(fn (string $key): bool => (float) ($row[$key] ?? 0) > 0);
            $hasDetails = filled($row['details'] ?? null);
            if (! $hasName && ! $hasAmounts && ! $hasDetails) {
                continue;
            }

            $flight = round((float) ($row['flight_amount'] ?? 0), 2);
            $hotel = round((float) ($row['hotel_amount'] ?? 0), 2);
            $cab = round((float) ($row['cab_amount'] ?? 0), 2);
            $fee = round((float) ($row['fee_amount'] ?? 0), 2);
            $total = round((float) ($row['total_amount'] ?? 0), 2);
            if ($total <= 0) {
                $total = round($flight + $hotel + $cab + $fee, 2);
            }

            $safeRows[] = [
                'title' => $title,
                'first_name' => $this->nullableString($row['first_name'] ?? null, 120),
                'middle_name' => $this->nullableString($row['middle_name'] ?? null, 120),
                'surname' => $this->nullableString($row['surname'] ?? null, 120),
                'dob' => blank($row['dob'] ?? null) ? null : $row['dob'],
                'passenger_type' => $this->cleanPassengerType($row['passenger_type'] ?? 'Adult'),
                'flight_amount' => number_format($flight, 2, '.', ''),
                'hotel_amount' => number_format($hotel, 2, '.', ''),
                'cab_amount' => number_format($cab, 2, '.', ''),
                'fee_amount' => number_format($fee, 2, '.', ''),
                'total_amount' => number_format($total, 2, '.', ''),
                'details' => filled($row['details'] ?? null) ? trim((string) $row['details']) : null,
            ];
        }

        return $safeRows;
    }

    private function passengerRowsText(array $passengers): string
    {
        return implode("\n", array_map(function (array $passenger): string {
            $name = trim(implode(' ', array_filter([
                $this->cleanPassengerTitle($passenger['title'] ?? null),
                $passenger['first_name'] ?? null,
                $passenger['middle_name'] ?? null,
                $passenger['surname'] ?? null,
            ])));

            return $name.'|'.number_format((float) ($passenger['total_amount'] ?? 0), 2, '.', '');
        }, $passengers));
    }

    private function nullableString(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function cleanPassengerTitle(mixed $value): ?string
    {
        $title = $this->nullableString($value, 40);

        return $title !== null && strcasecmp($title, 'Title') === 0 ? null : $title;
    }

    private function cleanPassengerType(mixed $value): string
    {
        $type = strtolower(trim((string) ($value ?: 'Adult')));

        return match ($type) {
            'child', 'children' => 'Child',
            'infant', 'infrant', 'infants' => 'Infant',
            'youth', 'youths' => 'Youth',
            default => 'Adult',
        };
    }


    // ALL_BOOKINGS_BATCH_LIST_V1_20261009
    private function formatBookingManagerRowsFast(
        Collection $bookings,
        Request $request
    ): Collection {
        if ($bookings->isEmpty()) {
            return collect();
        }

        $bookingIds =
            $bookings
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->filter()
                ->unique()
                ->values();

        $paymentRows =
            Schema::hasTable(
                'booking_payment_rows'
            )
                ? DB::table(
                    'booking_payment_rows'
                )
                    ->whereIn(
                        'booking_id',
                        $bookingIds
                    )
                    ->orderBy(
                        'payment_date'
                    )
                    ->orderBy('id')
                    ->get()
                    ->groupBy(
                        'booking_id'
                    )
                : collect();

        $passengerRows =
            Schema::hasTable(
                'booking_passengers'
            )
                ? DB::table(
                    'booking_passengers'
                )
                    ->whereIn(
                        'booking_id',
                        $bookingIds
                    )
                    ->orderBy('id')
                    ->get()
                    ->groupBy(
                        'booking_id'
                    )
                : collect();

        $latestReceipts =
            Schema::hasTable(
                'booking_receipts'
            )
                ? DB::table(
                    'booking_receipts'
                )
                    ->whereIn(
                        'booking_id',
                        $bookingIds
                    )
                    ->orderBy(
                        'booking_id'
                    )
                    ->orderByDesc(
                        'created_at'
                    )
                    ->orderByDesc('id')
                    ->get()
                    ->unique(
                        'booking_id'
                    )
                    ->keyBy(
                        'booking_id'
                    )
                : collect();

        $latestEsign =
            Schema::hasTable(
                'esign_documents'
            )
                ? DB::table(
                    'esign_documents'
                )
                    ->whereIn(
                        'booking_id',
                        $bookingIds
                    )
                    ->orderBy(
                        'booking_id'
                    )
                    ->orderByDesc(
                        'created_at'
                    )
                    ->orderByDesc('id')
                    ->get()
                    ->unique(
                        'booking_id'
                    )
                    ->keyBy(
                        'booking_id'
                    )
                : collect();

        return
            $bookings
                ->map(
                    function (
                        object $booking
                    ) use (
                        $request,
                        $paymentRows,
                        $passengerRows,
                        $latestReceipts,
                        $latestEsign
                    ): array {
                        $bookingId =
                            (int) $booking->id;

                        $row =
                            $this->appendBookingPassengers(
                                (array) $booking,
                                $passengerRows
                                    ->get(
                                        $bookingId,
                                        collect()
                                    )
                                    ->map(
                                        fn (
                                            object $passenger
                                        ): array =>
                                            $this->safePassengerRow(
                                                (array) $passenger
                                            )
                                    )
                                    ->all()
                            );

                        $row =
                            $this->appendBookingManagerPaymentSummary(
                                $row,
                                $paymentRows
                                    ->get(
                                        $bookingId,
                                        collect()
                                    )
                                    ->map(
                                        fn (
                                            object $payment
                                        ): array =>
                                            (array) $payment
                                    )
                                    ->all()
                            );

                        return
                            $this->formatBookingManagerRowFast(
                                $row,
                                $request,
                                $latestReceipts->get(
                                    $bookingId
                                ),
                                $latestEsign->get(
                                    $bookingId
                                )
                            );
                    }
                )
                ->values();
    }

    private function appendBookingManagerPaymentSummary(
        array $booking,
        array $rows
    ): array {
        $totalPaid =
            round(
                array_sum(
                    array_map(
                        fn (
                            array $row
                        ): float =>
                            (float) (
                                $row['amount']
                                ?? 0
                            ),
                        $rows
                    )
                ),
                2
            );

        $saleTotal =
            $this->bookingSaleTotal(
                $booking
            );

        if ($saleTotal <= 0) {
            $paymentStatus =
                $totalPaid > 0
                    ? 'Total Unresolved'
                    : 'Unpaid';
        } elseif ($totalPaid <= 0.009) {
            $paymentStatus =
                'Unpaid';
        } elseif (
            $totalPaid
            <
            $saleTotal - 0.009
        ) {
            $paymentStatus =
                'Partial Paid';
        } elseif (
            $totalPaid
            >
            $saleTotal + 0.009
        ) {
            $paymentStatus =
                'Overpaid';
        } else {
            $paymentStatus =
                'Paid';
        }

        return [
            ...$booking,

            'payment_rows' =>
                $rows,

            'total_paid' =>
                number_format(
                    $totalPaid,
                    2,
                    '.',
                    ''
                ),

            'payment_status' =>
                $paymentStatus,

            'sale_total_resolved' =>
                $saleTotal > 0,

            'resolved_sale_total' =>
                number_format(
                    $saleTotal,
                    2,
                    '.',
                    ''
                ),

            'overpaid_amount' =>
                number_format(
                    $saleTotal > 0
                        ? max(
                            0,
                            $totalPaid
                            - $saleTotal
                        )
                        : 0,
                    2,
                    '.',
                    ''
                ),

            'remaining_balance' =>
                number_format(
                    max(
                        0,
                        $saleTotal
                        - $totalPaid
                    ),
                    2,
                    '.',
                    ''
                ),
        ];
    }

    private function formatBookingManagerRowFast(
        array $booking,
        Request $request,
        ?object $latestReceipt,
        ?object $esign
    ): array {
        $totalAmount =
            $this->bookingSaleTotal(
                $booking
            );

        $paidAmount =
            round(
                (float) (
                    $booking['total_paid']
                    ?? $booking[
                        'paid_amount'
                    ]
                    ?? 0
                ),
                2
            );

        $balance =
            max(
                0,
                $totalAmount
                - $paidAmount
            );

        $services =
            trim(
                (string) (
                    $booking['services']
                    ?? $booking[
                        'service_type'
                    ]
                    ?? '-'
                )
            );

        $destinationRoute =
            $this->bookingManagerDestination(
                $booking
            );

        $travelDate =
            $booking['departure_date']
            ?? $booking[
                'visa_expected_travel_date'
            ]
            ?? $booking[
                'hotel_check_in_date'
            ]
            ?? $booking[
                'transport_pickup_date'
            ]
            ?? null;

        $receiptId =
            $latestReceipt?->id;

        $role =
            RbacService::normalizeRole(
                $request
                    ->user()
                    ?->role
            );

        return [
            ...$booking,

            'service_type' =>
                $services ?: '-',

            'destination_route' =>
                $destinationRoute,

            'travel_date' =>
                $travelDate,

            'booking_date' =>
                $booking['booking_date']
                ?? $booking['created_at']
                ?? null,

            'agent_name' =>
                $booking['agent_name']
                ?? $booking[
                    'assigned_agent_name'
                ]
                ?? '-',

            'manager_total_amount' =>
                number_format(
                    $totalAmount,
                    2,
                    '.',
                    ''
                ),

            'manager_paid_amount' =>
                number_format(
                    $paidAmount,
                    2,
                    '.',
                    ''
                ),

            'manager_balance' =>
                number_format(
                    $balance,
                    2,
                    '.',
                    ''
                ),

            'receipt_no' =>
                $latestReceipt
                    ?->receipt_no,

            'receipt_status' =>
                $latestReceipt
                    ?->status,

            'receipt_view_url' =>
                $receiptId
                    ? url(
                        "/api/booking-receipts/{$receiptId}/view"
                    )
                    : null,

            'receipt_download_url' =>
                $receiptId
                    ? url(
                        "/api/booking-receipts/{$receiptId}/download"
                    )
                    : null,

            'invoice_status' =>
                $latestReceipt
                    ? (
                        $balance <= 0.01
                            ? 'Paid'
                            : 'Part paid'
                    )
                    : (
                        $balance > 0
                            ? 'Not issued'
                            : 'Ready'
                    ),

            'esign_status' =>
                $esign?->status
                ?? 'Not sent',

            'can_move_to_draft' =>
                $role
                === 'Super Admin',

            'can_delete' =>
                $role
                === 'Super Admin',
        ];
    }

    private function formatBookingManagerRow(array $booking, Request $request): array
    {
        $bookingId = (int) ($booking['id'] ?? 0);
        $latestReceipt = null;
        if ($bookingId > 0 && Schema::hasTable('booking_receipts')) {
            $latestReceipt = DB::table('booking_receipts')
                ->where('booking_id', $bookingId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
        }

        $esign = null;
        if ($bookingId > 0 && Schema::hasTable('esign_documents')) {
            $esign = DB::table('esign_documents')
                ->where('booking_id', $bookingId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
        }

        $totalAmount = $this->bookingSaleTotal($booking);
        $paidAmount = round((float) ($booking['total_paid'] ?? $booking['paid_amount'] ?? 0), 2);
        $balance = max(0, $totalAmount - $paidAmount);
        $services = trim((string) ($booking['services'] ?? $booking['service_type'] ?? '-'));
        $destinationRoute = $this->bookingManagerDestination($booking);
        $travelDate = $booking['departure_date']
            ?? $booking['visa_expected_travel_date']
            ?? $booking['hotel_check_in_date']
            ?? $booking['transport_pickup_date']
            ?? null;

        $receiptId = $latestReceipt?->id;
        $role = RbacService::normalizeRole($request->user()?->role);

        return [
            ...$booking,
            'service_type' => $services ?: '-',
            'destination_route' => $destinationRoute,
            'travel_date' => $travelDate,
            'booking_date' => $booking['booking_date'] ?? $booking['created_at'] ?? null,
            'agent_name' => $booking['agent_name'] ?? $booking['assigned_agent_name'] ?? '-',
            'manager_total_amount' => number_format($totalAmount, 2, '.', ''),
            'manager_paid_amount' => number_format($paidAmount, 2, '.', ''),
            'manager_balance' => number_format($balance, 2, '.', ''),
            'receipt_no' => $latestReceipt?->receipt_no,
            'receipt_status' => $latestReceipt?->status,
            'receipt_view_url' => $receiptId ? url("/api/booking-receipts/{$receiptId}/view") : null,
            'receipt_download_url' => $receiptId ? url("/api/booking-receipts/{$receiptId}/download") : null,
            'invoice_status' => $latestReceipt ? ($balance <= 0.01 ? 'Paid' : 'Part paid') : ($balance > 0 ? 'Not issued' : 'Ready'),
            'esign_status' => $esign?->status ?? 'Not sent',
            'can_move_to_draft' => $role === 'Super Admin',
            'can_delete' => $role === 'Super Admin',
        ];
    }

    private function bookingManagerDestination(array $booking): string
    {
        $origin = trim((string) ($booking['departure_airport'] ?? $booking['origin'] ?? ''));
        $destination = trim((string) ($booking['destination_airport'] ?? $booking['destination'] ?? ''));
        if ($origin !== '' || $destination !== '') {
            return trim($origin.' to '.$destination, ' to');
        }

        foreach (['visa_destination_country', 'hotel_city', 'hotel_country', 'transport_dropoff_location', 'transport_pickup_location'] as $column) {
            $value = trim((string) ($booking[$column] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '-';
    }

    // TASK79_APPROVED_REFUND_READ_SUMMARY_V1
    // Read-only, batched, approved refunds only.
    private function approvedCustomerRefundTotals(array $bookingIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $bookingIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === [] || !Schema::hasTable('finance_booking_transactions')) {
            return [];
        }

        $totals = [];

        foreach (array_chunk($ids, 400) as $chunk) {
            $rows = DB::table('finance_booking_transactions')
                ->select('booking_id')
                ->selectRaw('SUM(amount) AS refund_total')
                ->whereIn('booking_id', $chunk)
                ->where('entry_type', 'customer_refund')
                ->where('status', 'approved')
                ->groupBy('booking_id')
                ->get();

            foreach ($rows as $row) {
                $totals[(int) $row->booking_id] =
                    round((float) $row->refund_total, 2);
            }
        }

        return $totals;
    }

    private function enrichBookingRecords(Collection $bookings): Collection
    {
        if ($bookings->isEmpty()) {
            return $bookings;
        }

        $approvedRefundTotals = $this->approvedCustomerRefundTotals(
            $bookings->pluck('id')->all()
        );

        $paymentRows = Schema::hasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')
                ->whereIn('booking_id', $bookings->pluck('id'))
                ->orderBy('payment_date')
                ->orderBy('id')
                ->get()
                ->groupBy('booking_id')
            : collect();
        $passengerRows = Schema::hasTable('booking_passengers')
            ? DB::table('booking_passengers')
                ->whereIn('booking_id', $bookings->pluck('id'))
                ->orderBy('id')
                ->get()
                ->groupBy('booking_id')
            : collect();

        return $bookings->map(fn (object $booking): array => $this->appendBookingHotels(
            $this->appendBookingPaymentSummary(
                $this->appendBookingPassengers(
                    (array) $booking,
                    $passengerRows->get($booking->id, collect())
                        ->map(fn (object $row): array => $this->safePassengerRow((array) $row))
                        ->all()
                ),
                $paymentRows->get($booking->id, collect())
                    ->map(fn (object $row): array => $this->safePaymentRow((array) $row, (int) $booking->id))
                    ->all(),
                (float) ($approvedRefundTotals[(int) $booking->id] ?? 0)
            )
        ));
    }

    private function enrichBookingRecord(array $booking): array
    {
        if (empty($booking['id'])) {
            return $booking;
        }

        $approvedRefundTotals = $this->approvedCustomerRefundTotals(
            [(int) $booking['id']]
        );

        $paymentRows = Schema::hasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')
                ->where('booking_id', $booking['id'])
                ->orderBy('payment_date')
                ->orderBy('id')
                ->get()
                ->map(fn (object $row): array => $this->safePaymentRow((array) $row, (int) $booking['id']))
                ->all()
            : [];
        $passengerRows = Schema::hasTable('booking_passengers')
            ? DB::table('booking_passengers')
                ->where('booking_id', $booking['id'])
                ->orderBy('id')
                ->get()
                ->map(fn (object $row): array => $this->safePassengerRow((array) $row))
                ->all()
            : [];

        return $this->appendBookingHotels(
            $this->appendBookingPaymentSummary(
                $this->appendBookingPassengers($booking, $passengerRows),
                $paymentRows,
                (float) ($approvedRefundTotals[(int) $booking['id']] ?? 0)
            )
        );
    }

    // BOOKING_JOURNAL_PAYMENT_METHOD_SYNC_V1_20260819
    private function syncBookingPaymentRows(array $booking, array $rows, array $explicitDeleteIds = []): array
    {
        if (! Schema::hasTable('booking_payment_rows')) {
            return $booking;
        }

        $bookingId = (int) $booking['id'];

        // UNIVERSAL_BOOKING_PAYMENT_SYNC_V1
        $linkedReferences = DB::table('booking_payment_rows')
            ->where('booking_id', $bookingId)
            ->where('payment_reference', 'like', 'JOURNAL:%')
            ->pluck('payment_reference')
            ->filter()
            ->map(
                fn ($reference): string =>
                    trim((string) $reference)
            );

        if (
            Schema::hasTable('payment_link_requests')
            && Schema::hasColumn(
                'payment_link_requests',
                'booking_id'
            )
            && Schema::hasColumn(
                'payment_link_requests',
                'stripe_payment_intent_id'
            )
        ) {
            $linkedReferences =
                $linkedReferences->merge(
                    DB::table('payment_link_requests')
                        ->where(
                            'booking_id',
                            $bookingId
                        )
                        ->whereNotNull(
                            'stripe_payment_intent_id'
                        )
                        ->pluck(
                            'stripe_payment_intent_id'
                        )
                        ->filter()
                        ->map(
                            fn ($reference): string =>
                                trim(
                                    (string) $reference
                                )
                        )
                );
        }

        $linkedReferences =
            $linkedReferences
                ->filter(
                    fn (string $reference): bool =>
                        $reference !== ''
                )
                ->unique()
                ->values();

        $linkedRows =
            $linkedReferences->isEmpty()
                ? collect()
                : DB::table(
                    'booking_payment_rows'
                )
                    ->where(
                        'booking_id',
                        $bookingId
                    )
                    ->whereIn(
                        'payment_reference',
                        $linkedReferences
                    )
                    ->get([
                        'id',
                        'payment_reference',
                    ])
                    ->keyBy('id');

        $linkedReferenceSet =
            $linkedReferences->flip();

        // PAYMENT_LINKED_REFUND_V2: Existing refunded payment IDs must survive saves.
        $refundProtectedRows = collect();
        if (
            Schema::hasTable('finance_booking_transactions')
            && Schema::hasColumn('finance_booking_transactions', 'booking_payment_row_id')
        ) {
            $protectedIds = DB::table('finance_booking_transactions')
                ->where('booking_id', $bookingId)
                ->where('entry_type', 'customer_refund')
                ->whereNotNull('booking_payment_row_id')
                ->pluck('booking_payment_row_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->all();
            if ($protectedIds) {
                $refundProtectedRows = DB::table('booking_payment_rows')
                    ->where('booking_id', $bookingId)
                    ->whereIn('id', $protectedIds)
                    ->get()
                    ->keyBy('id');
                if ($refundProtectedRows->count() !== count($protectedIds)) {
                    throw ValidationException::withMessages([
                        'payment_rows' => 'A refund-linked payment is missing. Please contact Finance.',
                    ]);
                }
            }
        }
        $refundProtectedSeen = [];
        $safeRows = [];

        foreach ($rows as $index => $row) {
            $row = (array) $row;
            $rowId = (int) ($row['id'] ?? 0);

            if ($rowId > 0 && $refundProtectedRows->has($rowId)) {
                $saved = $refundProtectedRows->get($rowId);
                $sameAmount = abs(round((float) ($row['amount'] ?? 0), 2)
                    - round((float) $saved->amount, 2)) < 0.009;
                $incomingMethod = (string) ($row['method'] ?? '');
                $incomingMethod = $incomingMethod === 'Card' ? 'Credit Card' : $incomingMethod;
                $sameMethod = $incomingMethod === (string) $saved->method;
                $sameDate = (string) ($row['payment_date'] ?? '')
                    === (string) $saved->payment_date;
                if (! $sameAmount || ! $sameMethod || ! $sameDate) {
                    throw ValidationException::withMessages([
                        "payment_rows.$index" => 'A payment with an active refund cannot have its original amount, method or date changed.',
                    ]);
                }
                $refundProtectedSeen[$rowId] = true;
                continue;
            }

            $paymentReference = trim(
                (string) (
                    $row['payment_reference']
                    ?? ''
                )
            );

            // PAYMENT_LINK_ORIGINAL_REFERENCE_GUARD_V2
            // A linked payment cannot escape protection by changing its reference.
            if ($rowId > 0 && $linkedRows->has($rowId)) {
                $originalLinkedReference = trim(
                    (string) $linkedRows->get($rowId)->payment_reference
                );

                if ($paymentReference !== $originalLinkedReference) {
                    throw ValidationException::withMessages([
                        "payment_rows.$index.payment_reference" =>
                            'Linked payment reference cannot be changed. Refresh the booking.',
                    ]);
                }
            }

            // PAYMENT_EDIT_LINKED_IDENTITY_GUARD_V2
            // Never silently ignore edits or manufacture another payment.
            $linkedById = $rowId > 0 && $linkedRows->has($rowId);
            $linkedByReference = $paymentReference !== ''
                && $linkedReferenceSet->has($paymentReference);

            if ($linkedById || $linkedByReference) {
                if (! $linkedById) {
                    throw ValidationException::withMessages([
                        "payment_rows.$index" =>
                            'Linked payment identity mismatch. Refresh the booking.',
                    ]);
                }

                $saved = DB::table('booking_payment_rows')
                    ->where('booking_id', $bookingId)
                    ->where('id', $rowId)
                    ->first();

                if (! $saved
                    || trim((string) $saved->payment_reference)
                        !== $paymentReference
                ) {
                    throw ValidationException::withMessages([
                        "payment_rows.$index" =>
                            'Linked payment reference changed. Refresh the booking.',
                    ]);
                }

                $incomingMethod = (string) ($row['method'] ?? '');
                if ($incomingMethod === 'Card') {
                    $incomingMethod = 'Credit Card';
                }

                $protectedChanged =
                    abs(
                        round((float) ($row['amount'] ?? 0), 2)
                        - round((float) $saved->amount, 2)
                    ) >= 0.005
                    || $incomingMethod !== (string) $saved->method
                    || substr((string) ($row['payment_date'] ?? ''), 0, 10)
                        !== substr((string) $saved->payment_date, 0, 10);

                if ($protectedChanged) {
                    throw ValidationException::withMessages([
                        "payment_rows.$index" =>
                            'This payment was received through a payment link or Finance Journal. Its settled amount, method and date cannot be overwritten from Booking Payment Edit. Use a reconciled Finance correction.',
                    ]);
                }

                $manualCharge = $row['manual_bank_charge'] ?? null;
                DB::table('booking_payment_rows')
                    ->where('booking_id', $bookingId)
                    ->where('id', $rowId)
                    ->update([
                        'reference_note' => filled($row['reference_note'] ?? null)
                            ? trim((string) $row['reference_note'])
                            : null,
                        'manual_bank_charge' => filled($manualCharge)
                            ? number_format((float) $manualCharge, 2, '.', '')
                            : null,
                        'updated_at' => now(),
                    ]);

                continue;
            }

            $safeRows[] = [
                'original_id' => $rowId,
                'values' => $this->sanitizeBookingPaymentRow(
                    $row,
                    $index,
                    $bookingId
                ),
            ];
        }

        foreach ($refundProtectedRows->keys() as $protectedId) {
            if (! isset($refundProtectedSeen[(int) $protectedId])) {
                throw ValidationException::withMessages([
                    'payment_rows' => 'A payment with an active refund cannot be deleted.',
                ]);
            }
        }

        // FINANCIAL_PAYMENT_EDIT_IDENTITY_V1
        // Preserve original payment IDs; insert only genuinely new rows.
        $replaceableRows = DB::table('booking_payment_rows')
            ->where('booking_id', $bookingId);

        if ($linkedRows->isNotEmpty()) {
            $replaceableRows->whereNotIn(
                'id',
                $linkedRows->keys()->map(
                    fn ($id): int => (int) $id
                )->all()
            );
        }

        if ($refundProtectedRows->isNotEmpty()) {
            $replaceableRows->whereNotIn(
                'id',
                $refundProtectedRows->keys()->map(
                    fn ($id): int => (int) $id
                )->all()
            );
        }

        $existingIds = $replaceableRows
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $existingIdSet = array_fill_keys($existingIds, true);
        $submittedExistingIds = [];
        $now = now();

        foreach ($safeRows as $item) {
            $originalId = (int) $item['original_id'];
            $values = $item['values'];

            if ($originalId > 0) {
                if (
                    ! isset($existingIdSet[$originalId])
                    || isset($submittedExistingIds[$originalId])
                ) {
                    throw ValidationException::withMessages([
                        'payment_rows' =>
                            'Invalid or duplicate payment ID. Refresh the booking and try again.',
                    ]);
                }

                DB::table('booking_payment_rows')
                    ->where('booking_id', $bookingId)
                    ->where('id', $originalId)
                    ->update([
                        ...$values,
                        'updated_at' => $now,
                    ]);

                $submittedExistingIds[$originalId] = true;
                continue;
            }

            DB::table('booking_payment_rows')
                ->insert([
                    ...$values,
                    'booking_id' => $bookingId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        $removedIds = array_values(array_filter(
            $existingIds,
            fn (int $id): bool =>
                ! isset($submittedExistingIds[$id])
        ));

        // TASK77_STALE_PAYMENT_GUARD_V1
        // A stale booking form must not silently erase payments
        // another employee added after the form was opened.
        $authorizedDeleteIds = array_values(array_unique(
            array_map('intval', $explicitDeleteIds)
        ));

        $actualDeleteIds = $removedIds;

        sort($authorizedDeleteIds, SORT_NUMERIC);
        sort($actualDeleteIds, SORT_NUMERIC);

        if ($authorizedDeleteIds !== $actualDeleteIds) {
            throw ValidationException::withMessages([
                'payment_rows' =>
                    'Payments changed or a deletion was not explicitly confirmed. Refresh the booking before saving. No payment was deleted.',
            ]);
        }

        if ($removedIds !== []) {
            DB::table('booking_payment_rows')
                ->where('booking_id', $bookingId)
                ->whereIn('id', $removedIds)
                ->delete();
        }

        app(
            \App\Services\BookingPaymentStateService::class
        )->syncTotals(
            $bookingId
        );

        return $this->enrichBookingRecord(
            $this->records->find(
                'bookings',
                $bookingId
            ) ?? $booking
        );
    }

    private function sanitizeBookingPaymentRow(array $row, int $index, int $bookingId): array
    {
        $method = (string) ($row['method'] ?? '');
        $method = $method === 'Card' ? 'Credit Card' : $method;

        $bankMethodHeads = [
            'ANNA Bank' => 9,
            'Brightsun Bank' => 17,
            'Company to Company Bank Transfer' => 31,
            'Lloyd Bank' => 54,
            'Pakistan Bank Account' => 64,
            'Revolut Bank' => 69,
            'Rothak International - Alfalah Bank' => 70,
            'Skylords Barclays Bank' => 73,
        ];

        $selectedBankHeadId = $bankMethodHeads[$method] ?? null;

        if ($selectedBankHeadId !== null) {
            $row['transaction_head_id'] = $selectedBankHeadId;
        }

        $syncExisting = null;
        if (filled($row['id'] ?? null)) {
            $syncExisting = DB::table('booking_payment_rows')
                ->where('booking_id', $bookingId)
                ->where('id', (int) $row['id'])
                ->first();
        }

        $bankBookSyncKey = trim(
            (string) (
                $syncExisting?->bank_book_sync_key
                ?? ''
            )
        );

        if ($bankBookSyncKey === '') {
            $bankBookSyncKey = (string) \Illuminate\Support\Str::uuid();
        }

        $transactionHeadId =
            filled($row['transaction_head_id'] ?? null)
                ? (int) $row['transaction_head_id']
                : (
                    filled($syncExisting?->transaction_head_id)
                        ? (int) $syncExisting->transaction_head_id
                        : null
                );

        if ($method === 'Bank Transfer' || $selectedBankHeadId !== null) {
            $validBankHead = $transactionHeadId
                ? DB::table('finance_transaction_heads')
                    ->where('id', $transactionHeadId)
                    ->where('account_type', 'bank')
                    ->where('is_active', true)
                    ->exists()
                : false;

            if (! $validBankHead) {
                throw ValidationException::withMessages([
                    "payment_rows.$index.transaction_head_id"
                        => 'Please select a valid bank account for Bank Transfer.',
                ]);
            }
        }

        $financeJournalEntryId =
            filled($syncExisting?->finance_journal_entry_id)
                ? (int) $syncExisting->finance_journal_entry_id
                : null;

        $safe = [
            'method' => $method,
            'amount' => number_format((float) ($row['amount'] ?? 0), 2, '.', ''),
            'manual_bank_charge' => filled($row['manual_bank_charge'] ?? null)
                ? number_format((float) $row['manual_bank_charge'], 2, '.', '')
                : null,
            'payment_date' => $row['payment_date'] ?? now('Asia/Karachi')->toDateString(),
            'reference_note' => filled($row['reference_note'] ?? null) ? trim((string) $row['reference_note']) : null,
            'card_holder_name' => null,
            'card_last4' => null,
            'card_expiry_month' => null,
            'card_expiry_year' => null,
            'payment_reference' => filled($row['payment_reference'] ?? null) ? trim((string) $row['payment_reference']) : null,
            'transaction_head_id' => $transactionHeadId,
            'bank_book_sync_key' => $bankBookSyncKey,
            'finance_journal_entry_id' => $financeJournalEntryId,
        ];

        if (! in_array($method, ['Credit Card', 'Debit Card'], true)) {
            return $safe;
        }

        $holder = trim((string) ($row['card_holder_name'] ?? ''));
        $last4 = preg_replace('/\D+/', '', (string) ($row['card_last4'] ?? '')) ?: '';
        if ($last4 === '') {
            $last4 = substr(preg_replace('/\D+/', '', (string) ($row['card_number'] ?? '')) ?: '', -4);
        }
        $month = filled($row['card_expiry_month'] ?? null) ? (int) $row['card_expiry_month'] : null;
        $year = filled($row['card_expiry_year'] ?? null) ? (int) $row['card_expiry_year'] : null;

        if ($last4 === '' && filled($row['id'] ?? null)) {
            $existing = DB::table('booking_payment_rows')
                ->where('booking_id', $bookingId)
                ->where('id', $row['id'])
                ->whereIn('method', ['Card', 'Credit Card', 'Debit Card'])
                ->first();
            if ($existing) {
                return [
                    ...$safe,
                    'card_holder_name' => $holder ?: $existing->card_holder_name,
                    'card_last4' => $existing->card_last4,
                    'card_expiry_month' => $month ?: $existing->card_expiry_month,
                    'card_expiry_year' => $year ?: $existing->card_expiry_year,
                    'payment_reference' => $safe['payment_reference'] ?: $existing->payment_reference,
                ];
            }
        }

        if ($holder === '' || strlen($last4) !== 4) {
            throw ValidationException::withMessages([
                "payment_rows.{$index}.card" => 'Enter card holder name and last 4 digits only. Do not enter full card number or CVC.',
            ]);
        }

        if (($month !== null && ($month < 1 || $month > 12)) || ($year !== null && $year < 2020)) {
            throw ValidationException::withMessages([
                "payment_rows.{$index}.card_expiry" => 'Enter a valid optional card expiry month and year.',
            ]);
        }

        return [
            ...$safe,
            'card_holder_name' => $holder,
            'card_last4' => $last4,
            'card_expiry_month' => $month,
            'card_expiry_year' => $year,
        ];
    }

    // MULTI_SERVICE_CRM_TOTAL_V1
    // MULTI_SERVICE_PRICE_DETAILS_V2
    private function bookingPriceDetails(array $booking): array
    {
        $bookingId = (int) ($booking['id'] ?? 0);
        $passengers = $booking['passengers'] ?? [];
        $hotels = $booking['additional_hotels'] ?? [];

        if (!is_iterable($passengers)) {
            $passengers = [];
        }

        if (!is_iterable($hotels)) {
            $hotels = [];
        }

        if (
            $bookingId > 0
            && count(is_array($passengers) ? $passengers : iterator_to_array($passengers)) === 0
            && Schema::hasTable('booking_passengers')
        ) {
            $passengers = DB::table('booking_passengers')
                ->where('booking_id', $bookingId)
                ->get([
                    'flight_amount',
                    'hotel_amount',
                    'cab_amount',
                    'fee_amount',
                    'total_amount',
                ]);
        }

        if (
            $bookingId > 0
            && count(is_array($hotels) ? $hotels : iterator_to_array($hotels)) === 0
            && Schema::hasTable('booking_hotels')
        ) {
            $hotels = DB::table('booking_hotels')
                ->where('booking_id', $bookingId)
                ->get(['hotel_total_amount']);
        }

        // MULTI_SERVICE_PAYMENT_HISTORY_CHECK_V1
        $hasRecordedPayments =
            (float) ($booking['paid_amount'] ?? 0) > 0;

        if (
            !$hasRecordedPayments
            && $bookingId > 0
            && Schema::hasTable('booking_payment_rows')
        ) {
            $hasRecordedPayments = DB::table(
                'booking_payment_rows'
            )
                ->where('booking_id', $bookingId)
                ->exists();
        }

        return app(BookingServicePriceCalculator::class)
            ->analyze(
                $booking,
                $passengers,
                $hotels,
                $hasRecordedPayments
            );
    }

    private function bookingSaleTotal(array $booking): float
    {

        // MULTI_SERVICE_SAFE_TOTAL_V2
        $serviceTokens = array_values(array_filter(
            array_map(
                static fn (string $value): string =>
                    trim(strtolower($value)),
                explode(',', (string) ($booking['services'] ?? ''))
            )
        ));

        if (count($serviceTokens) >= 2) {
            return (float) $this->bookingPriceDetails(
                $booking
            )['total'];
        }

        $candidates = [
            $booking['sale_price'] ?? null,
            $booking['total_amount'] ?? null,
        ];

        $services = collect(explode(',', strtolower((string) ($booking['services'] ?? ''))))
            ->map(fn (string $service): string => trim($service))
            ->filter();

        if ($services->contains('visa')) {
            $candidates[] = $booking['visa_total_amount'] ?? null;
        }

        if ($services->contains('hotel')) {
            $candidates[] = $booking['hotel_total_amount'] ?? null;
        }

        if ($services->contains('transportation') || $services->contains('transport')) {
            $candidates[] = $booking['transport_total_amount'] ?? null;
        }

        if (($booking['passengers'] ?? []) !== []) {
            $candidates[] = array_sum(array_map(fn (array $row): float => (float) ($row['total_amount'] ?? 0), $booking['passengers']));
        }

        $candidates[] = $booking['passenger_total'] ?? null;

        foreach ($candidates as $candidate) {
            $amount = round((float) ($candidate ?? 0), 2);
            if ($amount > 0) {
                return $amount;
            }
        }

        return 0.0;
    }

    private function appendBookingPaymentSummary(array $booking, array $rows, float $approvedRefunds = 0.0): array
    {
        $totalPaid = round(array_sum(array_map(
            fn (array $row): float =>
                (float) ($row['amount'] ?? 0),
            $rows
        )), 2);

        $saleTotal =
            $this->bookingSaleTotal($booking);

        $displayedCharges = round(
            array_sum(
                array_map(
                    fn (array $row): float =>
                        $row['bank_charge_status']
                            === 'actual'
                            ? (float) (
                                $row['bank_charge_display']
                                ?? 0
                            )
                            : 0,
                    $rows
                )
            ),
            2
        );

        $supplierCharge =
            $this->actualSupplierBankCharge(
                $booking
            );

        // PAYMENT_STATE_SEPARATION_V2
        if ($saleTotal <= 0) {
            $paymentStatus =
                $totalPaid > 0
                    ? 'Total Unresolved'
                    : 'Unpaid';
        } elseif ($totalPaid <= 0.009) {
            $paymentStatus = 'Unpaid';
        } elseif ($totalPaid < $saleTotal - 0.009) {
            $paymentStatus = 'Partial Paid';
        } elseif ($totalPaid > $saleTotal + 0.009) {
            $paymentStatus = 'Overpaid';
        } else {
            $paymentStatus = 'Paid';
        }

        $overpaidAmount =
            $saleTotal > 0
                ? max(
                    0,
                    $totalPaid - $saleTotal
                )
                : 0;

        return [
            ...$booking,

            'payment_rows' => $rows,

            'approved_refunds_total' => number_format(
                max(0, $approvedRefunds), 2, '.', ''
            ),

            'total_paid' => number_format(
                $totalPaid,
                2,
                '.',
                ''
            ),

            'payment_status' =>
                $paymentStatus,

            'sale_total_resolved' =>
                $saleTotal > 0,

            'resolved_sale_total' =>
                number_format(
                    $saleTotal,
                    2,
                    '.',
                    ''
                ),

            'overpaid_amount' =>
                number_format(
                    $overpaidAmount,
                    2,
                    '.',
                    ''
                ),

            'remaining_balance' => number_format(
                max(
                    0,
                    $saleTotal - $totalPaid
                ),
                2,
                '.',
                ''
            ),

            'displayed_bank_charge_total' =>
                number_format(
                    $displayedCharges,
                    2,
                    '.',
                    ''
                ),

            'supplier_bank_charge_display' =>
                $supplierCharge['amount'],

            'supplier_bank_charge_status' =>
                $supplierCharge['status'],

            'supplier_bank_charge_source_label' =>
                $supplierCharge['source_label'],
        ];
    }

    private function appendBookingPassengers(array $booking, array $rows): array
    {
        if ($rows === []) {
            $legacyName = trim(implode(' ', array_filter([
                $booking['passenger_title'] ?? null,
                $booking['passenger_first_name'] ?? null,
                $booking['passenger_middle_name'] ?? null,
                $booking['passenger_surname'] ?? null,
            ])));
            if ($legacyName !== '') {
                $rows[] = [
                    'title' => $booking['passenger_title'] ?? null,
                    'first_name' => $booking['passenger_first_name'] ?? null,
                    'middle_name' => $booking['passenger_middle_name'] ?? null,
                    'surname' => $booking['passenger_surname'] ?? null,
                    'dob' => $booking['passenger_dob'] ?? null,
                    'passenger_type' => $this->cleanPassengerType($booking['passenger_type'] ?? 'Adult'),
                    'flight_amount' => $booking['passenger_flight_total'] ?? 0,
                    'hotel_amount' => $booking['passenger_hotel_total'] ?? 0,
                    'cab_amount' => $booking['passenger_cab_total'] ?? 0,
                    'fee_amount' => $booking['passenger_fee'] ?? 0,
                    'total_amount' => $booking['passenger_total'] ?? $booking['sale_price'] ?? 0,
                    'details' => $booking['passenger_rows'] ?? null,
                ];
            }
        }

        return [
            ...$booking,
            'passengers' => $rows,
        ];
    }

    // BOOKING_INFORMATIONAL_BANK_CHARGES_20260819
    private function safePaymentRow(
        array $row,
        ?int $bookingId = null
    ): array {
        $row['masked_card'] = filled(
            $row['card_last4'] ?? null
        )
            ? '**** **** **** '
                .$row['card_last4']
            : null;

        $charge =
            $this->actualBookingBankCharge(
                $row,
                $bookingId
            );

        $manualBankCharge =
            filled(
                $row['manual_bank_charge']
                ?? null
            )
                ? round(
                    (float) $row['manual_bank_charge'],
                    2
                )
                : null;

        if (
            $charge['status'] !== 'actual'
            && $manualBankCharge !== null
        ) {
            $charge =
                $this->bankChargeDisplay(
                    $manualBankCharge,
                    'actual',
                    'Manual bank charge',
                    null
                );
        }

        $amount = round(
            (float) ($row['amount'] ?? 0),
            2
        );

        $row['bank_charge_display'] =
            $charge['amount'];

        $row['bank_charge_status'] =
            $charge['status'];

        $row['bank_charge_source_label'] =
            $charge['source_label'];

        $row['bank_charge_source_reference'] =
            $charge['source_reference'];

        $row['net_bank_received'] =
            $charge['status'] === 'actual'
                ? number_format(
                    max(
                        0,
                        $amount
                        - (float) $charge['amount']
                    ),
                    2,
                    '.',
                    ''
                )
                : null;

        return $row;
    }

    private function actualBookingBankCharge(
        array $row,
        ?int $bookingId
    ): array {
        $method = trim(
            (string) ($row['method'] ?? '')
        );

        if ($method === 'Cash') {
            return $this->bankChargeDisplay(
                0,
                'actual',
                'Cash — no bank deduction',
                null
            );
        }

        if ($method === 'Stripe') {
            return $this
                ->actualStripeBookingCharge(
                    $row,
                    $bookingId
                );
        }

        return $this
            ->actualStatementBookingCharge(
                array_filter([
                    $row['payment_reference']
                        ?? null,

                    $row['reference_note']
                        ?? null,
                ]),

                $row['payment_date']
                    ?? null
            );
    }

    private function actualStripeBookingCharge(
        array $row,
        ?int $bookingId
    ): array {
        if (
            ! Schema::hasTable(
                'payment_link_requests'
            )
            || ! $bookingId
        ) {
            return $this->pendingBankCharge(
                'Awaiting exact Stripe balance-transaction fee.'
            );
        }

        $amount = round(
            (float) ($row['amount'] ?? 0),
            2
        );

        $references = collect([
            $row['payment_reference']
                ?? null,

            $row['reference_note']
                ?? null,
        ])
            ->filter()
            ->map(
                fn ($value): string =>
                    trim((string) $value)
            )
            ->values();

        if ($references->isEmpty()) {
            return $this->pendingBankCharge(
                'Add the Stripe payment reference for exact matching.'
            );
        }

        $query = DB::table(
            'payment_link_requests'
        )
            ->where(
                'booking_id',
                $bookingId
            )
            ->where(
                'status',
                'paid'
            )
            ->whereNotNull(
                'stripe_fee'
            );

        $query->where(
            function (
                $referenceQuery
            ) use ($references): void {
                foreach (
                    $references
                    as $index => $reference
                ) {
                    $method =
                        $index === 0
                            ? 'where'
                            : 'orWhere';

                    $referenceQuery->{$method}(
                        function (
                            $candidate
                        ) use ($reference): void {
                            $candidate
                                ->where(
                                    'request_no',
                                    $reference
                                )
                                ->orWhere(
                                    'stripe_payment_intent_id',
                                    $reference
                                )
                                ->orWhere(
                                    'stripe_checkout_session_id',
                                    $reference
                                )
                                ->orWhere(
                                    'stripe_charge_id',
                                    $reference
                                )
                                ->orWhere(
                                    'balance_transaction_id',
                                    $reference
                                );
                        }
                    );
                }
            }
        );

        $matched = $query
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->first(
                function (
                    object $request
                ) use ($amount): bool {
                    $gross = round(
                        (float) (
                            $request->gross_amount
                            ?? $request->paid_amount
                            ?? $request->amount
                            ?? 0
                        ),
                        2
                    );

                    return abs(
                        $gross - $amount
                    ) < 0.01;
                }
            );

        if (! $matched) {
            return $this->pendingBankCharge(
                'Awaiting exact Stripe balance-transaction fee.'
            );
        }

        return $this->bankChargeDisplay(
            (float) $matched->stripe_fee,
            'actual',
            'Actual Stripe balance-transaction fee',

            $matched->balance_transaction_id
                ?: $matched
                    ->stripe_payment_intent_id
                ?: $matched->request_no
        );
    }

    private function actualStatementBookingCharge(
        array $references,
        mixed $paymentDate = null
    ): array {
        if (
            ! Schema::hasTable(
                'finance_bank_transactions'
            )
            || ! Schema::hasTable(
                'finance_bank_statement_imports'
            )
        ) {
            return $this->pendingBankCharge(
                'Awaiting exact imported bank-statement charge.'
            );
        }

        $needles = collect($references)
            ->map(
                fn ($value): string =>
                    strtolower(
                        trim((string) $value)
                    )
            )
            ->filter(
                fn (string $value): bool =>
                    mb_strlen($value) >= 4
            )
            ->unique()
            ->values();

        if ($needles->isEmpty()) {
            return $this->pendingBankCharge(
                'Add a payment or supplier reference for exact statement matching.'
            );
        }

        $query = DB::table(
            'finance_bank_transactions as transaction'
        )
            ->join(
                'finance_bank_statement_imports as statement',
                'statement.id',
                '=',
                'transaction.import_id'
            )
            ->where(
                'transaction.money_out',
                '>',
                0
            )
            ->where(
                function ($status): void {
                    $status
                        ->whereNull(
                            'transaction.status'
                        )
                        ->orWhere(
                            'transaction.status',
                            '!=',
                            'ignored'
                        );
                }
            );

        if (filled($paymentDate)) {
            $timestamp = strtotime(
                (string) $paymentDate
            );

            if ($timestamp !== false) {
                $query->whereBetween(
                    'transaction.transaction_date',
                    [
                        date(
                            'Y-m-d',
                            strtotime(
                                '-10 days',
                                $timestamp
                            )
                        ),

                        date(
                            'Y-m-d',
                            strtotime(
                                '+10 days',
                                $timestamp
                            )
                        ),
                    ]
                );
            }
        }

        $matched = $query
            ->orderByDesc(
                'transaction.transaction_date'
            )
            ->orderByDesc(
                'transaction.id'
            )
            ->limit(250)
            ->get([
                'transaction.id',
                'transaction.transaction_date',
                'transaction.description',
                'transaction.reference',
                'transaction.money_out',
                'transaction.currency',
                'statement.bank_name',
                'statement.account_name',
                'statement.account_last4',
            ])
            ->first(
                function (
                    object $transaction
                ) use ($needles): bool {
                    $text = strtolower(
                        trim(
                            (string) (
                                $transaction
                                    ->description
                                ?? ''
                            )
                            .' '
                            .(string) (
                                $transaction
                                    ->reference
                                ?? ''
                            )
                        )
                    );

                    $isCharge = preg_match(
                        '/\bcharges?\b|\bfees?\b|\bcommission\b|non-gbp trans/i',
                        $text
                    ) === 1;

                    return $isCharge
                        && $needles->contains(
                            fn (
                                string $needle
                            ): bool =>
                                str_contains(
                                    $text,
                                    $needle
                                )
                        );
                }
            );

        if (! $matched) {
            return $this->pendingBankCharge(
                'Awaiting exact imported bank-statement charge.'
            );
        }

        $account = trim(
            implode(
                ' ',
                array_filter([
                    $matched->bank_name
                        ?? null,

                    $matched->account_name
                        ?? null,

                    filled(
                        $matched->account_last4
                        ?? null
                    )
                        ? '••••'
                            .trim(
                                (string)
                                $matched
                                    ->account_last4
                            )
                        : null,
                ])
            )
        );

        return $this->bankChargeDisplay(
            (float) $matched->money_out,
            'actual',

            trim(
                'Actual bank-statement charge'
                .(
                    $account !== ''
                        ? ' — '.$account
                        : ''
                )
            ),

            $matched->reference
                ?: 'Bank transaction #'
                    .$matched->id
        );
    }

    private function actualSupplierBankCharge(
        array $booking
    ): array {
        if (
            (float) (
                $booking['supplier_payable']
                ?? 0
            ) <= 0
        ) {
            return $this->pendingBankCharge(
                'No supplier transfer is recorded.'
            );
        }

        $reference = trim(
            (string) (
                $booking['supplier_reference']
                ?? ''
            )
        );

        if ($reference === '') {
            return $this->pendingBankCharge(
                'Add the supplier transfer reference for exact matching.'
            );
        }

        return $this
            ->actualStatementBookingCharge(
                [$reference],
                null
            );
    }

    private function pendingBankCharge(
        string $label
    ): array {
        return $this->bankChargeDisplay(
            null,
            'pending',
            $label,
            null
        );
    }

    private function bankChargeDisplay(
        ?float $amount,
        string $status,
        string $sourceLabel,
        ?string $sourceReference
    ): array {
        return [
            'amount' =>
                $amount === null
                    ? null
                    : number_format(
                        round($amount, 2),
                        2,
                        '.',
                        ''
                    ),

            'status' => $status,

            'source_label' =>
                $sourceLabel,

            'source_reference' =>
                $sourceReference,
        ];
    }

    private function safePassengerRow(array $row): array
    {
        return [
            'id' => $row['id'] ?? null,
            'title' => $row['title'] ?? null,
            'first_name' => $row['first_name'] ?? null,
            'middle_name' => $row['middle_name'] ?? null,
            'surname' => $row['surname'] ?? null,
            'dob' => $row['dob'] ?? null,
            'passenger_type' => $this->cleanPassengerType($row['passenger_type'] ?? 'Adult'),
            'flight_amount' => $row['flight_amount'] ?? 0,
            'hotel_amount' => $row['hotel_amount'] ?? 0,
            'cab_amount' => $row['cab_amount'] ?? 0,
            'fee_amount' => $row['fee_amount'] ?? 0,
            'total_amount' => $row['total_amount'] ?? 0,
            'details' => $row['details'] ?? null,
        ];
    }

    private function redactCardInput(Request $request, ?array $rows): void
    {
        if ($rows === null) {
            return;
        }

        $request->merge([
            'payment_rows' => array_map(function (array $row): array {
                unset($row['card_number'], $row['cvc']);

                return $row;
            }, $rows),
        ]);
    }

    private function upsertBookingCustomer(array $data): ?int
    {
        $name = trim((string) ($data['customer_name'] ?? ''));
        $email = strtolower(trim((string) ($data['customer_email'] ?? '')));
        $phone = $this->normalizePhone((string) ($data['customer_phone'] ?? $data['phone_no'] ?? ''));

        if ($name === '' || ($phone === '' && $email === '')) {
            return $this->customerIdByName($name);
        }

        $suffix = $phone !== '' ? substr(preg_replace('/\D+/', '', $phone) ?? '', -8) : '';
        $query = DB::table('crm_customers')->where(function ($customerQuery) use ($suffix, $email): void {
            if ($suffix !== '') {
                $customerQuery->where('phone', 'like', '%'.$suffix.'%');
            }
            if ($email !== '') {
                $suffix !== ''
                    ? $customerQuery->orWhereRaw('LOWER(email) = ?', [$email])
                    : $customerQuery->whereRaw('LOWER(email) = ?', [$email]);
            }
        });

        $existing = $query->first();
        $customerData = [
            'name' => $name,
            'phone' => $phone ?: null,
            'email' => $email ?: null,
            'city' => $data['customer_city'] ?? null,
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('crm_customers')->where('id', $existing->id)->update($customerData);

            return (int) $existing->id;
        }

        return (int) DB::table('crm_customers')->insertGetId([
            ...$customerData,
            'customer_type' => 'Individual',
            'lifetime_value' => 0,
            'created_at' => now(),
        ]);
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return $digits === '' ? '' : '+'.$digits;
    }

    private function nextBookingNumber(): string
    {
        $max = DB::table('bookings')
            ->where('booking_no', 'like', 'RR-%')
            ->selectRaw("MAX(CAST(SUBSTRING(booking_no, 4) AS UNSIGNED)) as max_number")
            ->value('max_number');

        $next = max(1000, (int) $max) + 1;

        do {
            $bookingNo = 'RR-'.$next;
            $exists = DB::table('bookings')->where('booking_no', $bookingNo)->exists();
            $next++;
        } while ($exists);

        return $bookingNo;
    }

    private function normalizeTask(array $data): array
    {
        if (array_key_exists('related_to', $data)) {
            if (Schema::hasColumn('crm_tasks', 'customer_id')) {
                $data['customer_id'] = $this->customerIdByName((string) $data['related_to']);
            }

            if (Schema::hasColumn('crm_tasks', 'lead_id')) {
                $data['lead_id'] = DB::table('crm_leads')->where('name', $data['related_to'])->value('id');
            }
        }

        if (array_key_exists('assignee', $data) && Schema::hasColumn('crm_tasks', 'assignee_id')) {
            $data['assignee_id'] = $this->userIdByName((string) $data['assignee']);
        }

        return $data;
    }

    private function normalizePayment(array $data): array
    {
        if (blank($data['invoice_no'] ?? null)) {
            $data['invoice_no'] = $this->nextInvoiceNumber();
        }

        if (Schema::hasColumn('payments', 'customer_id')) {
            $data['customer_id'] = $this->customerIdByContact(
                (string) ($data['customer_name'] ?? ''),
                (string) ($data['customer_email'] ?? ''),
                (string) ($data['customer_phone'] ?? '')
            );

            if ($data['customer_id'] && filled($data['passport_no'] ?? null)) {
                DB::table('crm_customers')->where('id', $data['customer_id'])->update([
                    'passport_no' => $data['passport_no'],
                    'updated_at' => now(),
                ]);
            }
        }

        if (array_key_exists('booking_no', $data) && Schema::hasColumn('payments', 'booking_id')) {
            $data['booking_id'] = DB::table('bookings')->where('booking_no', $data['booking_no'])->value('id');
        }

        if (array_key_exists('agent_name', $data) && Schema::hasColumn('payments', 'agent_id')) {
            $data['agent_id'] = $this->userIdByName((string) $data['agent_name']);
        }

        return $data;
    }

    private function nextInvoiceNumber(): string
    {
        $prefix = 'INV-'.now('Asia/Karachi')->format('Y').'-';
        $start = strlen($prefix) + 1;

        $max = DB::table('payments')
            ->where('invoice_no', 'like', $prefix.'%')
            ->selectRaw("MAX(CAST(SUBSTRING(invoice_no, {$start}) AS UNSIGNED)) as max_number")
            ->value('max_number');

        $next = max(5000, (int) $max) + 1;

        do {
            $invoiceNo = $prefix.$next;
            $exists = DB::table('payments')->where('invoice_no', $invoiceNo)->exists();
            $next++;
        } while ($exists);

        return $invoiceNo;
    }

    private function normalizeVisaCase(array $data): array
    {
        if (array_key_exists('customer_name', $data) && Schema::hasColumn('visa_cases', 'customer_id')) {
            $data['customer_id'] = $this->customerIdByName((string) $data['customer_name']);
        }

        return $data;
    }

    private function normalizeCommission(array $data): array
    {
        if (array_key_exists('agent_name', $data) && Schema::hasColumn('commissions', 'user_id')) {
            $data['user_id'] = $this->userIdByName((string) $data['agent_name']);
        }

        if (array_key_exists('booking_no', $data) && Schema::hasColumn('commissions', 'booking_id')) {
            $data['booking_id'] = DB::table('bookings')->where('booking_no', $data['booking_no'])->value('id');
        }

        return $data;
    }

    private function customerIdByName(string $name): ?int
    {
        if ($name === '') {
            return null;
        }

        $id = DB::table('crm_customers')->where('name', $name)->value('id');

        return $id ? (int) $id : null;
    }

    private function customerIdByContact(string $name, string $email, string $phone): ?int
    {
        $phoneSuffix = substr(preg_replace('/\D+/', '', $phone) ?? '', -8);

        if ($name === '' && $email === '' && $phoneSuffix === '') {
            return null;
        }

        $id = DB::table('crm_customers')
            ->where(function ($query) use ($name, $email, $phoneSuffix): void {
                if ($name !== '') {
                    $query->where('name', $name);
                }

                if ($email !== '') {
                    $name === '' ? $query->where('email', $email) : $query->orWhere('email', $email);
                }

                if ($phoneSuffix !== '') {
                    ($name === '' && $email === '')
                        ? $query->where('phone', 'like', '%'.$phoneSuffix.'%')
                        : $query->orWhere('phone', 'like', '%'.$phoneSuffix.'%');
                }
            })
            ->value('id');

        return $id ? (int) $id : null;
    }

    private function userIdByName(string $name): ?int
    {
        if ($name === '') {
            return null;
        }

        $id = DB::table('users')->where('name', $name)->value('id');

        return $id ? (int) $id : null;
    }
}
