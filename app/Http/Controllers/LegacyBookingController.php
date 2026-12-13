<?php

namespace App\Http\Controllers;

use App\Services\BookingDocumentService;
use App\Services\PersonalDataCipher;
use App\Services\RbacService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class LegacyBookingController extends Controller
{
    public function show(Request $request, int $booking)
    {
        $row = DB::table('bookings')->where('id', $booking)->first();
        abort_unless($row, 404, 'Booking not found.');

        $this->authorizeBooking($request, (array) $row);

        $cipher = app(PersonalDataCipher::class);
        $bookingData = $cipher->decryptRecursive((array) $row);

        $passengers = Schema::hasTable('booking_passengers')
            ? DB::table('booking_passengers')
                ->where('booking_id', $booking)
                ->orderBy('id')
                ->get()
                ->map(fn ($item) => (array) $cipher->decryptRecursive($item))
            : collect();

        $payments = Schema::hasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')
                ->where('booking_id', $booking)
                ->orderBy('payment_date')
                ->orderBy('id')
                ->get()
                ->map(fn ($item) => (array) $item)
            : collect();

        $documents = collect();

        if (
            str_starts_with((string) ($bookingData['booking_no'] ?? ''), 'LEGACY-')
            && Schema::hasTable('legacy_panel_import_map')
            && Schema::hasTable('customer_documents')
        ) {
            $legacyNo = substr((string) $bookingData['booking_no'], strlen('LEGACY-'));

            $documents = DB::table('legacy_panel_import_map as m')
                ->join('customer_documents as d', 'd.id', '=', 'm.local_id')
                ->where('m.entity', 'booking_document')
                ->where('m.legacy_id', 'like', $legacyNo.'|%')
                ->select('d.*')
                ->orderBy('d.created_at')
                ->orderBy('d.id')
                ->get()
                ->map(function ($document) use ($legacyNo): array {
                    return [
                        ...(array) $document,
                        'preview_url' => route('legacy-bookings.documents.preview', [
                            'legacyNo' => $legacyNo,
                            'document' => $document->id,
                        ]),
                        'download_url' => route('legacy-bookings.documents.download', [
                            'legacyNo' => $legacyNo,
                            'document' => $document->id,
                        ]),
                    ];
                });
        }

        $customer = null;

        if (
            ! empty($bookingData['customer_id'])
            && Schema::hasTable('crm_customers')
        ) {
            $customer = DB::table('crm_customers')
                ->where('id', $bookingData['customer_id'])
                ->first();

            $customer = $customer
                ? (array) $cipher->decryptRecursive($customer)
                : null;
        }

        // LEGACY_DUPLICATE_TO_NEW_BOOKING_V1
        $duplicateBooking = null;

        if (
            str_starts_with(
                (string) ($bookingData['booking_no'] ?? ''),
                'LEGACY-'
            )
            && Schema::hasTable('legacy_panel_import_map')
        ) {
            $legacyNumber = substr(
                (string) $bookingData['booking_no'],
                strlen('LEGACY-')
            );

            $duplicateId = DB::table('legacy_panel_import_map')
                ->where('entity', 'booking_duplicate')
                ->where(function ($query) use ($legacyNumber) {
                    $query
                        ->where('legacy_id', $legacyNumber)
                        ->orWhere(
                            'legacy_id',
                            'like',
                            $legacyNumber.'|duplicate|%'
                        );
                })
                ->orderByDesc('id')
                ->value('local_id');

            if ($duplicateId) {
                $duplicateBooking = DB::table('bookings')
                    ->where('id', $duplicateId)
                    ->first([
                        'id',
                        'booking_no',
                        'booking_date',
                        'status',
                    ]);
            }
        }

        return view('legacy-booking-detail', [
            'booking' => $bookingData,
            'passengers' => $passengers,
            'payments' => $payments,
            'documents' => $documents,
            'customer' => $customer,
            'duplicateBooking' => $duplicateBooking,
            'canDuplicate' => RbacService::can(
                $request->user()?->role,
                'bookings',
                'create'
            ),
        ]);
    }


    public function showLegacyNumber(Request $request, string $legacyNo)
    {
        $legacyNo = preg_replace('/[^0-9]/', '', $legacyNo);

        abort_if($legacyNo === '', 404, 'Legacy booking not found.');

        $bookingId = DB::table('bookings')
            ->where('booking_no', 'LEGACY-'.$legacyNo)
            ->value('id');

        abort_unless($bookingId, 404, 'Legacy booking not found.');

        return $this->show($request, (int) $bookingId);
    }


    public function duplicate(
        Request $request,
        string $legacyNo
    ) {
        $legacyNo = preg_replace(
            '/[^0-9]/',
            '',
            $legacyNo
        );

        abort_if(
            $legacyNo === '',
            404,
            'Legacy booking not found.'
        );

        // LEGACY_BOOKING_DUPLICATE_ACCESS_GATE_V2_20261007
        $this->authorizeLegacyAccess($request);

        abort_unless(
            RbacService::can(
                $request->user()?->role,
                'bookings',
                'create'
            ),
            403,
            'You do not have permission to create bookings.'
        );

        abort_unless(
            Schema::hasTable('legacy_panel_import_map'),
            503,
            'Legacy duplicate tracking is not available.'
        );

        $cipher = app(PersonalDataCipher::class);
        $user = $request->user();

        $result = DB::transaction(
            function () use (
                $request,
                $legacyNo,
                $cipher,
                $user
            ): array {
                $legacyBooking = DB::table('bookings')
                    ->where(
                        'booking_no',
                        'LEGACY-'.$legacyNo
                    )
                    ->lockForUpdate()
                    ->first();

                abort_unless(
                    $legacyBooking,
                    404,
                    'Legacy booking not found.'
                );

                $this->authorizeBooking(
                    $request,
                    (array) $legacyBooking
                );

                $rawBooking = (array) $legacyBooking;
                $legacyData = (array)
                    $cipher->decryptRecursive(
                        $rawBooking
                    );

                $bookingColumns = array_flip(
                    Schema::getColumnListing(
                        'bookings'
                    )
                );

                $copy = array_intersect_key(
                    $legacyData,
                    $bookingColumns
                );

                unset($copy['id']);

                $now = now();

                $copy['booking_no'] =
                    $this->nextBookingNumber();

                $copy['booking_date'] =
                    now('Europe/London')
                        ->toDateString();

                $copy['status'] = 'Inquiry';
                $copy['paid_amount'] = '0.00';

                // LEGACY_DUPLICATE_CUSTOMER_NAME_RECOVERY_V1_20261007
                if (
                    $this->isPlaceholderCustomerName(
                        $copy['customer_name']
                        ?? null
                    )
                ) {
                    $copy['customer_name'] =
                        $this->recoverLegacyCustomerName(
                            (int) $legacyNo,
                            (int) $legacyBooking->id,
                            $legacyData,
                            $cipher
                        );
                }

                abort_if(
                    $this->isPlaceholderCustomerName(
                        $copy['customer_name']
                        ?? null
                    ),
                    422,
                    'Legacy booking customer name could not be recovered safely. Correct the customer name before duplicating.'
                );

                // LEGACY_DUPLICATE_SAFE_REQUIRED_FIELDS_V1

                if (blank($copy['package_title'] ?? null)) {
                    $copy['package_title'] =
                        $copy['airline']
                        ?? $copy['hotel_name']
                        ?? $copy['services']
                        ?? 'Travel Service';
                }

                if (blank($copy['destination'] ?? null)) {
                    $copy['destination'] =
                        $copy['destination_airport']
                        ?? $copy['visa_destination_country']
                        ?? $copy['hotel_city']
                        ?? $copy['transport_dropoff_location']
                        ?? 'Travel';
                }

                if (blank($copy['departure_date'] ?? null)) {
                    $copy['departure_date'] =
                        $copy['booking_date'];
                }

                if (blank($copy['pax'] ?? null)) {
                    $copy['pax'] = 1;
                }

                if (
                    isset(
                        $bookingColumns['due_date']
                    )
                ) {
                    $copy['due_date'] = null;
                }

                if (
                    isset(
                        $bookingColumns['lead_id']
                    )
                ) {
                    $copy['lead_id'] = null;
                }

                if (
                    isset(
                        $bookingColumns['deleted_at']
                    )
                ) {
                    $copy['deleted_at'] = null;
                }

                if (
                    isset(
                        $bookingColumns[
                            'created_by_user_id'
                        ]
                    )
                ) {
                    $copy['created_by_user_id'] =
                        $user?->id;
                }

                if (
                    isset(
                        $bookingColumns[
                            'created_by_name'
                        ]
                    )
                ) {
                    $copy['created_by_name'] =
                        $user?->name;
                }

                if (
                    isset(
                        $bookingColumns[
                            'created_by_role'
                        ]
                    )
                ) {
                    $copy['created_by_role'] =
                        $user?->role;
                }

                if (
                    isset(
                        $bookingColumns['agent_name']
                    )
                ) {
                    $role =
                        RbacService::normalizeRole(
                            $user?->role
                        );

                    if (
                        $role === 'Agent'
                        || blank(
                            $copy['agent_name']
                            ?? null
                        )
                    ) {
                        $copy['agent_name'] =
                            $user?->name;
                    }
                }

                $originalNote =
                    $this->sanitizeLegacyText(
                        $copy['booking_note']
                        ?? null
                    );

                // LEGACY_BOOKING_REFERENCE_V1
                $originNote =
                    'Duplicated from LEGACY-'
                    .$legacyNo
                    .' on '
                    .now('Europe/London')
                        ->format('d-M-Y H:i')
                    .' by '
                    .($user?->name ?: 'CRM user')
                    .'.'
                    ."\n\n"
                    .'Legacy Booking Reference: LEGACY-'
                    .$legacyNo;

                $copy['booking_note'] =
                    trim(
                        implode(
                            "\n\n",
                            array_filter([
                                $originalNote,
                                $originNote,
                            ])
                        )
                    );

                $copy['created_at'] = $now;
                $copy['updated_at'] = $now;

                $newBookingId = (int)
                    DB::table('bookings')
                        ->insertGetId($copy);

                if (
                    Schema::hasTable(
                        'booking_passengers'
                    )
                ) {
                    $passengerColumns =
                        array_flip(
                            Schema::getColumnListing(
                                'booking_passengers'
                            )
                        );

                    $legacyPassengers =
                        DB::table(
                            'booking_passengers'
                        )
                            ->where(
                                'booking_id',
                                $legacyBooking->id
                            )
                            ->orderBy('id')
                            ->get();

                    foreach (
                        $legacyPassengers
                        as $legacyPassenger
                    ) {
                        $rawPassenger =
                            (array) $legacyPassenger;

                        $passengerData =
                            (array)
                            $cipher
                                ->decryptRecursive(
                                    $rawPassenger
                                );

                        $passengerCopy =
                            array_intersect_key(
                                $passengerData,
                                $passengerColumns
                            );

                        unset(
                            $passengerCopy['id'],
                            $passengerCopy[
                                'booking_id'
                            ],
                            $passengerCopy[
                                'created_at'
                            ],
                            $passengerCopy[
                                'updated_at'
                            ]
                        );

                        $passengerCopy[
                            'booking_id'
                        ] = $newBookingId;

                        if (
                            isset(
                                $passengerColumns[
                                    'passport_no'
                                ]
                            )
                        ) {
                            $rawPassport =
                                (string) (
                                    $rawPassenger[
                                        'passport_no'
                                    ]
                                    ?? ''
                                );

                            $passengerCopy[
                                'passport_no'
                            ] =
                                str_starts_with(
                                    $rawPassport,
                                    'rrenc:v1:'
                                )
                                ? $rawPassport
                                : null;
                        }

                        if (
                            array_key_exists(
                                'details',
                                $passengerCopy
                            )
                        ) {
                            $passengerCopy[
                                'details'
                            ] =
                                $this
                                    ->sanitizeLegacyText(
                                        $passengerCopy[
                                            'details'
                                        ]
                                        ?? null
                                    );
                        }

                        $passengerCopy[
                            'created_at'
                        ] = $now;

                        $passengerCopy[
                            'updated_at'
                        ] = $now;

                        DB::table(
                            'booking_passengers'
                        )
                            ->insert(
                                $passengerCopy
                            );
                    }
                }

                DB::table(
                    'legacy_panel_import_map'
                )
                    ->insert([
                        'entity' =>
                            'booking_duplicate',
                        'legacy_id' =>
                            $legacyNo
                            .'|duplicate|'
                            .$newBookingId,
                        'local_id' =>
                            $newBookingId,
                        'created_at' =>
                            $now,
                        'updated_at' =>
                            $now,
                    ]);

                return [
                    'id' => $newBookingId,
                    'booking_no' =>
                        (string) $copy[
                            'booking_no'
                        ],
                    'already' => false,
                ];
            }
        );

        // LEGACY_DUPLICATE_ATTACHMENT_COPY_V1_20260914
        $attachmentSync = [
            'total' => 0,
            'copied' => 0,
            'existing' => 0,
            'missing' => 0,
        ];

        try {
            $attachmentSync =
                app(
                    \App\Services\LegacyBookingAttachmentCopyService::class
                )->copyToBooking(
                    $legacyNo,
                    (int) $result['id'],
                    $user?->id
                );
        } catch (\Throwable $exception) {
            report($exception);

            $attachmentSync['error'] =
                $exception->getMessage();
        }

        // LEGACY_DUPLICATE_NOTE_SYNC_V2_20260918
        try {
            app(
                \App\Services\LegacyBookingNoteCopyService::class
            )->copyToBooking(
                $legacyNo,
                (int) $result['id']
            );
        } catch (\Throwable $exception) {
            report($exception);
        }

        // LEGACY_DUPLICATE_PAYMENT_GUARD_V1
        // A duplicated legacy booking is a new sale record.
        // Historical receipts stay on the legacy source only.
        if (! $result['already']) {
            $duplicatedBookingId =
                (int) $result['id'];

            $removedDuplicatePaymentRows =
                DB::transaction(
                    function () use (
                        $duplicatedBookingId
                    ): int {
                        $removed = 0;

                        if (
                            Schema::hasTable(
                                'booking_payment_rows'
                            )
                        ) {
                            $removed =
                                DB::table(
                                    'booking_payment_rows'
                                )
                                    ->where(
                                        'booking_id',
                                        $duplicatedBookingId
                                    )
                                    ->delete();
                        }

                        app(
                            \App\Services\BookingPaymentStateService::class
                        )->syncTotals(
                            $duplicatedBookingId
                        );

                        return $removed;
                    }
                );

            if (
                $removedDuplicatePaymentRows > 0
                && Schema::hasTable(
                    'audit_logs'
                )
            ) {
                DB::table(
                    'audit_logs'
                )->insert([
                    'user_id' =>
                        $request->user()?->id,

                    'action' =>
                        'legacy_duplicate.payment_guard',

                    'auditable_type' =>
                        'bookings',

                    'auditable_id' =>
                        $duplicatedBookingId,

                    'old_values' =>
                        json_encode([
                            'unexpected_payment_rows' =>
                                $removedDuplicatePaymentRows,
                        ]),

                    'new_values' =>
                        json_encode([
                            'payment_rows' => 0,
                            'paid_amount' => '0.00',
                            'reason' =>
                                'Legacy duplicate must start without live payments.',
                        ]),

                    'ip_address' =>
                        $request->ip(),

                    'user_agent' =>
                        substr(
                            (string) $request->userAgent(),
                            0,
                            1000
                        ),

                    'created_at' =>
                        now(),

                    'updated_at' =>
                        now(),
                ]);
            }
        }

        if (! $result['already']) {
            try {
                app(
                    BookingDocumentService::class
                )->ensureForBooking(
                    $result['id']
                );
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $notice =
            'New booking '
            .$result['booking_no']
            .' created successfully. You can duplicate this legacy booking again whenever required. Open the Bookings tab and search this booking number to edit or continue it.';

        return redirect()
            ->route(
                'legacy-bookings.detail',
                [
                    'legacyNo' =>
                        $legacyNo,
                ]
            )
            ->with(
                'duplicate_notice',
                $notice
            )
            ->with(
                'duplicated_booking_no',
                $result['booking_no']
            );
    }


    public function previewDocument(
        Request $request,
        string $legacyNo,
        int $document
    ) {
        $file = $this->legacyDocument(
            $request,
            $legacyNo,
            $document
        );

        abort_unless(
            Storage::disk('local')->exists($file->file_path),
            404,
            'Legacy document file not found.'
        );

        return Storage::disk('local')->response(
            $file->file_path,
            $file->original_name ?: basename($file->file_path),
            [
                'Content-Type' => $file->mime_type ?: 'application/octet-stream',
                'Content-Disposition' => 'inline; filename="'.
                    addslashes(
                        $file->original_name ?: basename($file->file_path)
                    ).
                    '"',
            ]
        );
    }

    public function downloadDocument(
        Request $request,
        string $legacyNo,
        int $document
    ) {
        $file = $this->legacyDocument(
            $request,
            $legacyNo,
            $document
        );

        abort_unless(
            Storage::disk('local')->exists($file->file_path),
            404,
            'Legacy document file not found.'
        );

        return Storage::disk('local')->download(
            $file->file_path,
            $file->original_name ?: basename($file->file_path)
        );
    }

    private function legacyDocument(
        Request $request,
        string $legacyNo,
        int $document
    ): object {
        $legacyNo = preg_replace('/[^0-9]/', '', $legacyNo);

        abort_if($legacyNo === '', 404);

        $booking = DB::table('bookings')
            ->where('booking_no', 'LEGACY-'.$legacyNo)
            ->first();

        abort_unless($booking, 404, 'Legacy booking not found.');

        $this->authorizeBooking(
            $request,
            (array) $booking
        );

        $file = DB::table('legacy_panel_import_map as m')
            ->join(
                'customer_documents as d',
                'd.id',
                '=',
                'm.local_id'
            )
            ->where('m.entity', 'booking_document')
            ->where('m.local_id', $document)
            ->where(
                'm.legacy_id',
                'like',
                $legacyNo.'|%'
            )
            ->select('d.*')
            ->first();

        abort_unless(
            $file,
            404,
            'Document is not linked to this legacy booking.'
        );

        return $file;
    }

    private function nextBookingNumber(): string
    {
        $max = DB::table('bookings')
            ->where(
                'booking_no',
                'like',
                'RR-%'
            )
            ->selectRaw(
                "MAX(CAST(SUBSTRING(booking_no, 4) AS UNSIGNED)) as max_number"
            )
            ->value('max_number');

        $next = max(
            1000,
            (int) $max
        ) + 1;

        do {
            $bookingNo =
                'RR-'.$next;

            $exists =
                DB::table('bookings')
                    ->where(
                        'booking_no',
                        $bookingNo
                    )
                    ->exists();

            $next++;
        } while ($exists);

        return $bookingNo;
    }


    // LEGACY_DUPLICATE_CUSTOMER_NAME_RESOLVER_V1_20261007
    private function isPlaceholderCustomerName(
        mixed $value
    ): bool {
        $name = strtolower(
            trim(
                preg_replace(
                    '/\s+/',
                    ' ',
                    (string) $value
                ) ?? ''
            )
        );

        return $name === ''
            || in_array(
                $name,
                [
                    'walk-in customer',
                    'walk in customer',
                    'legacy customer',
                ],
                true
            );
    }


    private function recoverLegacyCustomerName(
        int $legacyNo,
        int $legacyBookingId,
        array $legacyData,
        PersonalDataCipher $cipher
    ): ?string {
        $current = trim(
            (string) (
                $legacyData['customer_name']
                ?? ''
            )
        );

        if (
            ! $this->isPlaceholderCustomerName(
                $current
            )
        ) {
            return $current;
        }

        $normalPhone =
            static function (
                mixed $value
            ): string {
                $digits =
                    preg_replace(
                        '/\D+/',
                        '',
                        (string) $value
                    ) ?? '';

                if (
                    str_starts_with(
                        $digits,
                        '44'
                    )
                    && strlen($digits) >= 11
                ) {
                    $digits =
                        '0'.substr(
                            $digits,
                            2
                        );
                }

                return $digits;
            };

        $phone =
            $normalPhone(
                $legacyData[
                    'customer_phone'
                ]
                ?? $legacyData[
                    'phone_no'
                ]
                ?? null
            );

        $email = strtolower(
            trim(
                (string) (
                    $legacyData[
                        'customer_email'
                    ]
                    ?? $legacyData[
                        'email'
                    ]
                    ?? ''
                )
            )
        );

        if (
            Schema::hasTable(
                'legacy_booking_archives'
            )
        ) {
            $candidates =
                DB::table(
                    'legacy_booking_archives'
                )
                    ->where(
                        'legacy_booking_no',
                        $legacyNo
                    )
                    ->get([
                        'customer_name',
                        'customer_phone',
                        'customer_email',
                    ]);

            $matched = collect();

            foreach (
                $candidates
                as $candidate
            ) {
                $name = trim(
                    (string) (
                        $candidate
                            ->customer_name
                        ?? ''
                    )
                );

                if (
                    $this
                        ->isPlaceholderCustomerName(
                            $name
                        )
                ) {
                    continue;
                }

                $score = 0;

                $candidateEmail =
                    strtolower(
                        trim(
                            (string) (
                                $candidate
                                    ->customer_email
                                ?? ''
                            )
                        )
                    );

                $candidatePhone =
                    $normalPhone(
                        $candidate
                            ->customer_phone
                        ?? null
                    );

                if (
                    $email !== ''
                    && $candidateEmail !== ''
                    && $email ===
                        $candidateEmail
                ) {
                    $score += 4;
                }

                if (
                    $phone !== ''
                    && $candidatePhone !== ''
                    && $phone ===
                        $candidatePhone
                ) {
                    $score += 3;
                }

                $matched->push([
                    'name' => $name,
                    'score' => $score,
                ]);
            }

            if (
                $matched->isNotEmpty()
            ) {
                $bestScore =
                    (int)
                    $matched->max('score');

                $bestNames =
                    $matched
                        ->where(
                            'score',
                            $bestScore
                        )
                        ->pluck('name')
                        ->unique(
                            fn ($name) =>
                                strtolower(
                                    trim(
                                        (string)
                                        $name
                                    )
                                )
                        )
                        ->values();

                if (
                    $bestScore > 0
                    && $bestNames->count()
                        === 1
                ) {
                    return trim(
                        (string)
                        $bestNames->first()
                    );
                }

                $allNames =
                    $matched
                        ->pluck('name')
                        ->unique(
                            fn ($name) =>
                                strtolower(
                                    trim(
                                        (string)
                                        $name
                                    )
                                )
                        )
                        ->values();

                if (
                    $allNames->count()
                    === 1
                ) {
                    return trim(
                        (string)
                        $allNames->first()
                    );
                }
            }
        }

        if (
            Schema::hasTable(
                'booking_passengers'
            )
        ) {
            $passenger =
                DB::table(
                    'booking_passengers'
                )
                    ->where(
                        'booking_id',
                        $legacyBookingId
                    )
                    ->orderBy('id')
                    ->first();

            if ($passenger) {
                $data =
                    (array)
                    $cipher
                        ->decryptRecursive(
                            (array)
                            $passenger
                        );

                $parts = array_values(
                    array_filter(
                        [
                            trim(
                                (string) (
                                    $data['title']
                                    ?? ''
                                )
                            ),
                            trim(
                                (string) (
                                    $data[
                                        'first_name'
                                    ]
                                    ?? ''
                                )
                            ),
                            trim(
                                (string) (
                                    $data[
                                        'middle_name'
                                    ]
                                    ?? ''
                                )
                            ),
                            trim(
                                (string) (
                                    $data[
                                        'surname'
                                    ]
                                    ?? ''
                                )
                            ),
                        ],
                        static fn (
                            string $part
                        ): bool =>
                            $part !== ''
                            && $part !==
                                '[Encrypted data unavailable]'
                    )
                );

                $name = trim(
                    implode(
                        ' ',
                        $parts
                    )
                );

                if (
                    ! $this
                        ->isPlaceholderCustomerName(
                            $name
                        )
                ) {
                    return $name;
                }
            }
        }

        return null;
    }


    private function sanitizeLegacyText(
        mixed $value
    ): ?string {
        $text = trim(
            (string) $value
        );

        if ($text === '') {
            return null;
        }

        $lines = preg_split(
            '/\R/',
            $text
        ) ?: [];

        $safeLines = array_filter(
            $lines,
            static function (
                string $line
            ): bool {
                return ! preg_match(
                    '/\b(cvv|cvc|card\s*(?:number|no)|passport\s*(?:number|no))\b/i',
                    $line
                );
            }
        );

        $safe = trim(
            implode(
                "\n",
                $safeLines
            )
        );

        if ($safe === '') {
            return null;
        }

        $safe = preg_replace(
            '/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/',
            '[redacted card number]',
            $safe
        );

        return trim(
            (string) $safe
        ) ?: null;
    }



    // LEGACY_BOOKING_ACCESS_GATE_V2_20261007
    private function authorizeLegacyAccess(
        Request $request
    ): void {
        $user = $request->user();

        $role =
            RbacService::normalizeRole(
                $user?->role
            );

        $email = strtolower(
            trim(
                (string) (
                    $user?->email
                    ?? ''
                )
            )
        );

        $awaisExcluded =
            (int) (
                $user?->id
                ?? 0
            ) === 17
            || $email ===
                'mawaisk308@gmail.com';

        abort_if(
            $awaisExcluded,
            403,
            'Legacy booking access denied.'
        );

        abort_unless(
            in_array(
                $role,
                [
                    'Super Admin',
                    'Admin',
                    'Manager',
                    'Team Lead',
                    'Agent',
                ],
                true
            ),
            403,
            'Legacy booking access denied.'
        );
    }

    private function authorizeBooking(
        Request $request,
        array $booking
    ): void {
        $user = $request->user();

        $role =
            RbacService::normalizeRole(
                $user?->role
            );

        $bookingNo =
            (string) (
                $booking['booking_no']
                ?? ''
            );

        if (
            str_starts_with(
                $bookingNo,
                'LEGACY-'
            )
        ) {
            $this->authorizeLegacyAccess($request);

            return;
        }

        /*
         * Preserve the existing ownership policy for
         * normal, non-Legacy Agent bookings.
         */
        if ($role !== 'Agent') {
            return;
        }

        if (
            isset(
                $booking['agent_name']
            )
            && (string) $booking[
                'agent_name'
            ] === (string) $user?->name
        ) {
            return;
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
                isset($booking[$column])
                && (int) $booking[$column]
                    === (int) $user?->id
            ) {
                return;
            }
        }

        if (! empty($booking['lead_id'])) {
            $allowed =
                DB::table('crm_leads')
                    ->where(
                        'id',
                        $booking['lead_id']
                    )
                    ->where(
                        'assigned_agent_id',
                        $user?->id
                    )
                    ->exists();

            if ($allowed) {
                return;
            }
        }

        abort(
            403,
            'This booking belongs to another agent.'
        );
    }
}
