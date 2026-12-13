<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Security\GeneratePlatformPasskeyRegistrationOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Support\WebAuthn;

class AttendanceSecurityController extends Controller
{
    private const UNLOCK_TTL_MINUTES = 5;

    private const CONTEXT_TTL_SECONDS = 600;

    /*
     * CARD_VISUAL_MATCHER_V4
     *
     * Daily scans intentionally allow moderate camera,
     * lighting and positioning differences. Ambiguous
     * matches between employees still fail closed.
     */
    private const MATCH_THRESHOLD = 0.66;

    private const MATCH_MARGIN = 0.04;

    public function enrollVisual(
        Request $request
    ): JsonResponse {
        $data = $request->validate([
            'email' => [
                'required',
                'email',
            ],

            'password' => [
                'required',
                'string',
            ],

            'scope' => [
                'required',
                'string',
                'in:agent,marketing',
            ],

            'images' => [
                'required',
                'array',
                'size:3',
            ],

            'images.*' => [
                'required',
                'string',
                'max:1500000',
            ],
        ]);

        $user = User::query()
            ->whereRaw(
                'LOWER(TRIM(email)) = ?',
                [
                    strtolower(
                        trim(
                            (string) $data['email']
                        )
                    ),
                ]
            )
            ->first();

        if (
            ! $user
            || ! Hash::check(
                (string) $data['password'],
                (string) $user->password
            )
        ) {
            throw ValidationException::withMessages([
                'email' =>
                    'The employee email or password is incorrect.',
            ]);
        }

        $this->assertEmployeeAllowed(
            $user,
            (string) $data['scope']
        );

        $card = $this->activeCardFor(
            (int) $user->id
        );

        $samples = [];

        foreach ($data['images'] as $image) {
            $samples[] =
                $this->visualSignature(
                    $image
                );
        }

        /*
         * CARD_VISUAL_MATCHER_V3
         *
         * Keep the three visual descriptors separately.
         * Averaging slightly misaligned samples can make
         * the same physical card harder to recognise.
         */
        $signature = [
            'version' => 2,

            'samples' =>
                $samples,

            'average' =>
                $this->averageSignatures(
                    $samples
                ),
        ];

        $now = now();

        $existing = DB::table(
            'employee_card_visual_profiles'
        )
            ->where(
                'user_id',
                $user->id
            )
            ->first();

        $payload = [
            'employee_card_id' =>
                $card->id,

            'signature' =>
                json_encode(
                    $signature,
                    JSON_THROW_ON_ERROR
                ),

            'sample_count' =>
                count($samples),

            'enrolled_at' =>
                $now,

            'enrolled_ip' =>
                $request->ip(),

            'user_agent' =>
                substr(
                    (string) $request->userAgent(),
                    0,
                    2000
                ),

            'updated_at' =>
                $now,
        ];

        if ($existing) {
            DB::table(
                'employee_card_visual_profiles'
            )
                ->where(
                    'id',
                    $existing->id
                )
                ->update($payload);
        } else {
            DB::table(
                'employee_card_visual_profiles'
            )->insert(
                $payload + [
                    'user_id' =>
                        $user->id,

                    'created_at' =>
                        $now,
                ]
            );
        }

        $this->putVisualContext(
            $request,
            $user,
            $card,
            true
        );

        return response()->json([
            'enrolled' => true,

            'agent' =>
                $this->employeePayload(
                    $user,
                    $card
                ),

            'has_passkey' =>
                $user->passkeys()
                    ->exists(),

            'message' =>
                'Employee card image registered successfully.',
        ]);
    }

    public function matchVisual(
        Request $request
    ): JsonResponse {
        $data = $request->validate([
            'image' => [
                'required',
                'string',
                'max:1500000',
            ],

            'scope' => [
                'required',
                'string',
                'in:agent,marketing',
            ],
        ]);

        $candidate =
            $this->visualSignature(
                (string) $data['image']
            );

        $profiles = DB::table(
            'employee_card_visual_profiles as visual'
        )
            ->join(
                'employee_cards as card',
                'card.id',
                '=',
                'visual.employee_card_id'
            )
            ->join(
                'users as user',
                'user.id',
                '=',
                'visual.user_id'
            )
            ->where(
                'card.status',
                'active'
            )
            ->whereRaw(
                'LOWER(TRIM(user.status)) = ?',
                ['active']
            )
            ->where(
                function ($query): void {
                    $query
                        ->whereNull(
                            'card.expires_at'
                        )
                        ->orWhere(
                            'card.expires_at',
                            '>',
                            now()
                        );
                }
            )
            ->get([
                'visual.user_id',
                'visual.employee_card_id',
                'visual.signature',
                'card.employee_code',
            ]);

        $matches = [];

        foreach ($profiles as $profile) {
            $user = User::query()
                ->find(
                    (int) $profile->user_id
                );

            if (
                ! $user
                || ! $this->scopeAllowed(
                    $user,
                    (string) $data['scope']
                )
            ) {
                continue;
            }

            $stored = json_decode(
                (string) $profile->signature,
                true
            );

            if (! is_array($stored)) {
                continue;
            }

            $score =
                $this->profileSimilarity(
                    $candidate,
                    $stored
                );

            if ($score >= 0) {
                $matches[] = [
                    'score' =>
                        $score,

                    'profile' =>
                        $profile,

                    'user' =>
                        $user,
                ];
            }
        }

        usort(
            $matches,
            static fn (
                array $left,
                array $right
            ): int =>
                $right['score']
                <=>
                $left['score']
        );

        $best =
            $matches[0]
            ?? null;

        $secondScore =
            $matches[1]['score']
            ?? -1.0;

        if (
            ! $best
            || $best['score']
                < self::MATCH_THRESHOLD
            || (
                count($matches) > 1
                && (
                    $best['score']
                    - $secondScore
                ) < self::MATCH_MARGIN
            )
        ) {
            return response()->json([
                'matched' => false,

                'code' =>
                    $profiles->isEmpty()
                        ? 'no_visual_profiles'
                        : 'card_not_recognized',

                'message' =>
                    'Employee card was not recognized. Keep the full card flat inside the frame and try again.',
            ], 422);
        }

        $user = $best['user'];

        $card = $this->activeCardFor(
            (int) $user->id
        );

        if (
            (int) $card->id
            !== (int) $best[
                'profile'
            ]->employee_card_id
        ) {
            return response()->json([
                'matched' => false,
                'code' => 'card_changed',
                'message' =>
                    'This card is no longer the active employee card.',
            ], 422);
        }

        $this->putVisualContext(
            $request,
            $user,
            $card,
            false
        );

        return response()->json([
            'matched' => true,

            'confidence' =>
                round(
                    (float) $best['score'],
                    4
                ),

            'agent' =>
                $this->employeePayload(
                    $user,
                    $card
                ),

            'has_passkey' =>
                $user->passkeys()
                    ->exists(),

            'message' =>
                'Employee card recognized successfully.',
        ]);
    }

    public function registrationOptions(
        Request $request,
        GeneratePlatformPasskeyRegistrationOptions $generate
    ): JsonResponse {
        [$user] =
            $this->registrationContext(
                $request
            );

        $options =
            $generate($user);

        $request
            ->session()
            ->put(
                'passkey.registration_options',
                WebAuthn::toJson(
                    $options
                )
            );

        return response()->json([
            'options' =>
                WebAuthn::toBrowserArray(
                    $options
                ),
        ]);
    }

    public function registerPasskey(
        PasskeyRegistrationRequest $request,
        StorePasskey $storePasskey
    ): JsonResponse {
        [
            $user,
            $card,
        ] = $this->registrationContext(
            $request
        );

        $passkey =
            $storePasskey(
                $user,
                $request
                    ->string('name')
                    ->toString(),
                $request->credential(),
                $request
                    ->registrationOptions()
            );

        $unlock =
            $this->issueUnlock(
                $request,
                $user,
                $card,
                'card_image_windows_hello'
            );

        return response()->json([
            'registered' => true,
            'verified' => true,

            'passkey' => [
                'id' =>
                    (int) $passkey->id,

                'name' =>
                    $passkey->name,
            ],

            'agent' =>
                $this->employeePayload(
                    $user,
                    $card
                ),

            'login_unlock_token' =>
                $unlock['token'],

            'login_unlock_expires_at' =>
                $unlock['expires_at'],

            'verification_method' =>
                'card_image_windows_hello',

            'message' =>
                'Windows Hello registered successfully.',
        ]);
    }

    public function verificationOptions(
        Request $request,
        GenerateVerificationOptions $generate
    ): JsonResponse {
        [$user] =
            $this->matchedContext(
                $request
            );

        if (
            ! $user->passkeys()
                ->exists()
        ) {
            return response()->json([
                'available' => false,

                'code' =>
                    'windows_hello_not_enrolled',

                'message' =>
                    'Windows Hello is not registered for this employee yet.',
            ], 422);
        }

        $options =
            $generate($user);

        $request
            ->session()
            ->put(
                'passkey.verification_options',
                WebAuthn::toJson(
                    $options
                )
            );

        return response()->json([
            'available' => true,

            'options' =>
                WebAuthn::toBrowserArray(
                    $options
                ),
        ]);
    }

    public function verifyPasskey(
        PasskeyVerificationRequest $request,
        VerifyPasskey $verify
    ): JsonResponse {
        [
            $user,
            $card,
        ] = $this->matchedContext(
            $request
        );

        $passkey =
            $verify(
                $request->credential(),
                $request
                    ->verificationOptions(),
                $user
            );

        if (
            (int) $passkey->user_id
            !== (int) $user->id
        ) {
            throw ValidationException::withMessages([
                'credential' =>
                    'Windows Hello does not belong to this employee.',
            ]);
        }

        $unlock =
            $this->issueUnlock(
                $request,
                $user,
                $card,
                'card_image_windows_hello'
            );

        return response()->json([
            'verified' => true,

            'agent' =>
                $this->employeePayload(
                    $user,
                    $card
                ),

            'login_unlock_token' =>
                $unlock['token'],

            'login_unlock_expires_at' =>
                $unlock['expires_at'],

            'verification_method' =>
                'card_image_windows_hello',

            'message' =>
                'Windows Hello verified successfully.',
        ]);
    }

    public function passwordFallback(
        Request $request
    ): JsonResponse {
        $data = $request->validate([
            'password' => [
                'required',
                'string',
            ],
        ]);

        [
            $user,
            $card,
        ] = $this->matchedContext(
            $request
        );

        if (
            ! Hash::check(
                (string) $data['password'],
                (string) $user->password
            )
        ) {
            throw ValidationException::withMessages([
                'password' =>
                    'The CRM password is incorrect.',
            ]);
        }

        $unlock =
            $this->issueUnlock(
                $request,
                $user,
                $card,
                'card_image_password_fallback'
            );

        return response()->json([
            'verified' => true,

            'agent' =>
                $this->employeePayload(
                    $user,
                    $card
                ),

            'login_unlock_token' =>
                $unlock['token'],

            'login_unlock_expires_at' =>
                $unlock['expires_at'],

            'verification_method' =>
                'card_image_password_fallback',

            'message' =>
                'Card and CRM password verified successfully.',
        ]);
    }

    private function issueUnlock(
        Request $request,
        User $user,
        object $card,
        string $method
    ): array {
        $now = now();

        $token =
            'RRT-ATT-2.'
            .Str::random(64);

        $expiresAt =
            $now->copy()
                ->addMinutes(
                    self::UNLOCK_TTL_MINUTES
                );

        DB::transaction(
            function () use (
                $request,
                $user,
                $card,
                $method,
                $now,
                $token,
                $expiresAt
            ): void {
                DB::table(
                    'agent_login_unlocks'
                )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->whereNull(
                        'consumed_at'
                    )
                    ->update([
                        'consumed_at' =>
                            $now,

                        'updated_at' =>
                            $now,
                    ]);

                DB::table(
                    'agent_login_unlocks'
                )->insert([
                    'user_id' =>
                        $user->id,

                    'employee_card_id' =>
                        $card->id,

                    'token_hash' =>
                        hash(
                            'sha256',
                            $token
                        ),

                    'verification_method' =>
                        $method,

                    'expires_at' =>
                        $expiresAt,

                    'consumed_at' =>
                        null,

                    'verification_ip' =>
                        $request->ip(),

                    'user_agent' =>
                        substr(
                            (string) $request->userAgent(),
                            0,
                            2000
                        ),

                    'created_at' =>
                        $now,

                    'updated_at' =>
                        $now,
                ]);
            }
        );

        return [
            'token' =>
                $token,

            'expires_at' =>
                $expiresAt
                    ->toISOString(),
        ];
    }

    private function putVisualContext(
        Request $request,
        User $user,
        object $card,
        bool $allowRegistration
    ): void {
        $now = now()->timestamp;

        $request->session()->put([
            'attendance_visual_user_id' =>
                (int) $user->id,

            'attendance_visual_card_id' =>
                (int) $card->id,

            'attendance_visual_matched_at' =>
                $now,
        ]);

        if ($allowRegistration) {
            $request
                ->session()
                ->put(
                    'attendance_visual_registration_at',
                    $now
                );
        }
    }

    private function matchedContext(
        Request $request
    ): array {
        return $this->context(
            $request,
            'attendance_visual_matched_at'
        );
    }

    private function registrationContext(
        Request $request
    ): array {
        return $this->context(
            $request,
            'attendance_visual_registration_at'
        );
    }

    private function context(
        Request $request,
        string $timeKey
    ): array {
        $userId =
            (int) $request
                ->session()
                ->get(
                    'attendance_visual_user_id',
                    0
                );

        $cardId =
            (int) $request
                ->session()
                ->get(
                    'attendance_visual_card_id',
                    0
                );

        $time =
            (int) $request
                ->session()
                ->get(
                    $timeKey,
                    0
                );

        if (
            $userId < 1
            || $cardId < 1
            || $time < 1
            || now()->timestamp - $time
                > self::CONTEXT_TTL_SECONDS
        ) {
            throw ValidationException::withMessages([
                'card' =>
                    'Card verification session expired. Scan the card again.',
            ]);
        }

        $user =
            User::query()
                ->find($userId);

        if (! $user) {
            throw ValidationException::withMessages([
                'card' =>
                    'Employee account could not be verified.',
            ]);
        }

        $this->assertEmployeeAllowed(
            $user
        );

        $card =
            $this->activeCardFor(
                $userId
            );

        if (
            (int) $card->id
            !== $cardId
        ) {
            throw ValidationException::withMessages([
                'card' =>
                    'The active employee card has changed. Scan it again.',
            ]);
        }

        return [
            $user,
            $card,
        ];
    }

    private function activeCardFor(
        int $userId
    ): object {
        $card = DB::table(
            'employee_cards'
        )
            ->where(
                'user_id',
                $userId
            )
            ->where(
                'status',
                'active'
            )
            ->where(
                function ($query): void {
                    $query
                        ->whereNull(
                            'expires_at'
                        )
                        ->orWhere(
                            'expires_at',
                            '>',
                            now()
                        );
                }
            )
            ->orderByDesc('id')
            ->first();

        if (! $card) {
            throw ValidationException::withMessages([
                'card' =>
                    'An active employee card is required.',
            ]);
        }

        return $card;
    }

    private function assertEmployeeAllowed(
        User $user,
        ?string $scope = null
    ): void {
        if (
            strtolower(
                trim(
                    (string) $user->status
                )
            ) !== 'active'
            || ! $this->attendanceEligible(
                $user
            )
        ) {
            throw ValidationException::withMessages([
                'email' =>
                    'This account is not enabled for card attendance.',
            ]);
        }

        if (
            $scope !== null
            && ! $this->scopeAllowed(
                $user,
                $scope
            )
        ) {
            throw ValidationException::withMessages([
                'email' =>
                    'This employee does not belong to the selected login panel.',
            ]);
        }
    }

    private function scopeAllowed(
        User $user,
        string $scope
    ): bool {
        $role =
            strtolower(
                trim(
                    (string) $user->role
                )
            );

        if ($scope === 'agent') {
            return $role === 'agent';
        }

        if ($scope !== 'marketing') {
            return false;
        }

        $profile = DB::table(
            'employee_attendance_profiles'
        )
            ->where(
                'user_id',
                $user->id
            )
            ->where(
                'attendance_required',
                true
            )
            ->first();

        if (! $profile) {
            return false;
        }

        return str_contains(
            strtolower(
                trim(
                    (string) $profile->department
                )
            ),
            'marketing'
        );
    }

    private function attendanceEligible(
        User $user
    ): bool {
        if (
            strtolower(
                trim(
                    (string) $user->role
                )
            ) === 'agent'
        ) {
            return true;
        }

        return DB::table(
            'employee_attendance_profiles'
        )
            ->where(
                'user_id',
                $user->id
            )
            ->where(
                'attendance_required',
                true
            )
            ->exists();
    }

    private function employeePayload(
        User $user,
        object $card
    ): array {
        $profile = DB::table(
            'employee_attendance_profiles'
        )
            ->where(
                'user_id',
                $user->id
            )
            ->first();

        return [
            'id' =>
                (int) $user->id,

            'name' =>
                $profile->display_name
                ?? $user->name,

            'email' =>
                $user->email,

            'role' =>
                $user->role,

            'employee_code' =>
                $card->employee_code,
        ];
    }

    private function visualSignature(
        string $dataUrl
    ): array {
        if (
            strlen($dataUrl)
            > 1500000
            || ! preg_match(
                '/^data:image\/(?:jpeg|png|webp);base64,/i',
                $dataUrl
            )
        ) {
            throw ValidationException::withMessages([
                'image' =>
                    'The card image could not be processed.',
            ]);
        }

        $comma =
            strpos(
                $dataUrl,
                ','
            );

        $binary =
            $comma === false
                ? false
                : base64_decode(
                    substr(
                        $dataUrl,
                        $comma + 1
                    ),
                    true
                );

        if (
            $binary === false
            || strlen($binary)
                > 1100000
        ) {
            throw ValidationException::withMessages([
                'image' =>
                    'The card image is too large or invalid.',
            ]);
        }

        $source =
            @imagecreatefromstring(
                $binary
            );

        if (! $source) {
            throw ValidationException::withMessages([
                'image' =>
                    'The card image could not be decoded.',
            ]);
        }

        $sourceWidth =
            imagesx($source);

        $sourceHeight =
            imagesy($source);

        if (
            $sourceWidth < 180
            || $sourceHeight < 280
        ) {
            imagedestroy($source);

            throw ValidationException::withMessages([
                'image' =>
                    'Keep the full card visible and slightly closer to the camera.',
            ]);
        }

        $width = 32;
        $height = 51;

        $aspect =
            $width
            / $height;

        $sourceAspect =
            $sourceWidth
            / $sourceHeight;

        if ($sourceAspect > $aspect) {
            $cropHeight =
                $sourceHeight;

            $cropWidth =
                (int) round(
                    $cropHeight
                    * $aspect
                );

            $sourceX =
                (int) floor(
                    (
                        $sourceWidth
                        - $cropWidth
                    ) / 2
                );

            $sourceY = 0;
        } else {
            $cropWidth =
                $sourceWidth;

            $cropHeight =
                (int) round(
                    $cropWidth
                    / $aspect
                );

            $sourceX = 0;

            $sourceY =
                (int) floor(
                    (
                        $sourceHeight
                        - $cropHeight
                    ) / 2
                );
        }

        $small =
            imagecreatetruecolor(
                $width,
                $height
            );

        imagecopyresampled(
            $small,
            $source,
            0,
            0,
            $sourceX,
            $sourceY,
            $width,
            $height,
            $cropWidth,
            $cropHeight
        );

        imagedestroy($source);

        $raw = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb =
                    imagecolorat(
                        $small,
                        $x,
                        $y
                    );

                $red =
                    ($rgb >> 16)
                    & 255;

                $green =
                    ($rgb >> 8)
                    & 255;

                $blue =
                    $rgb
                    & 255;

                $raw[] =
                    0.299 * $red
                    + 0.587 * $green
                    + 0.114 * $blue;
            }
        }

        imagedestroy($small);

        $edges = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $left =
                    $raw[
                        $y * $width
                        + max(
                            0,
                            $x - 1
                        )
                    ];

                $right =
                    $raw[
                        $y * $width
                        + min(
                            $width - 1,
                            $x + 1
                        )
                    ];

                $up =
                    $raw[
                        max(
                            0,
                            $y - 1
                        ) * $width
                        + $x
                    ];

                $down =
                    $raw[
                        min(
                            $height - 1,
                            $y + 1
                        ) * $width
                        + $x
                    ];

                $edges[] =
                    abs(
                        $right - $left
                    )
                    + abs(
                        $down - $up
                    );
            }
        }

        return [
            'version' => 1,
            'width' => $width,
            'height' => $height,

            'gray' =>
                $this->normalizeVector(
                    $raw
                ),

            'edge' =>
                $this->normalizeVector(
                    $edges
                ),
        ];
    }

    private function averageSignatures(
        array $signatures
    ): array {
        if (! $signatures) {
            throw ValidationException::withMessages([
                'images' =>
                    'Card image samples are required.',
            ]);
        }

        $gray =
            array_fill(
                0,
                count(
                    $signatures[0]['gray']
                ),
                0.0
            );

        $edge =
            array_fill(
                0,
                count(
                    $signatures[0]['edge']
                ),
                0.0
            );

        foreach ($signatures as $signature) {
            if (
                count($signature['gray'])
                    !== count($gray)
                || count($signature['edge'])
                    !== count($edge)
            ) {
                throw ValidationException::withMessages([
                    'images' =>
                        'Card samples could not be normalized.',
                ]);
            }

            foreach (
                $signature['gray']
                as $index => $value
            ) {
                $gray[$index] +=
                    $value;
            }

            foreach (
                $signature['edge']
                as $index => $value
            ) {
                $edge[$index] +=
                    $value;
            }
        }

        $count =
            count($signatures);

        return [
            'version' => 1,
            'width' => 32,
            'height' => 51,

            'gray' =>
                array_map(
                    static fn (
                        float $value
                    ): int =>
                        (int) round(
                            $value
                            / $count
                        ),
                    $gray
                ),

            'edge' =>
                array_map(
                    static fn (
                        float $value
                    ): int =>
                        (int) round(
                            $value
                            / $count
                        ),
                    $edge
                ),
        ];
    }

    private function normalizeVector(
        array $values
    ): array {
        if (! $values) {
            return [];
        }

        $mean =
            array_sum($values)
            / count($values);

        $variance = 0.0;

        foreach ($values as $value) {
            $variance +=
                ($value - $mean)
                ** 2;
        }

        $deviation =
            sqrt(
                $variance
                / count($values)
            );

        $deviation =
            max(
                $deviation,
                0.0001
            );

        return array_map(
            static function (
                float|int $value
            ) use (
                $mean,
                $deviation
            ): int {
                $value =
                    (
                        (float) $value
                        - $mean
                    )
                    / $deviation;

                $value =
                    max(
                        -3.0,
                        min(
                            3.0,
                            $value
                        )
                    );

                return (int) round(
                    $value
                    * 100
                );
            },
            $values
        );
    }

    private function profileSimilarity(
        array $candidate,
        array $stored
    ): float {
        if (
            ($stored['version'] ?? null)
                !== 2
        ) {
            return $this
                ->shiftTolerantSimilarity(
                    $candidate,
                    $stored
                );
        }

        $scores = [];

        foreach (
            ($stored['samples'] ?? [])
            as $sample
        ) {
            if (! is_array($sample)) {
                continue;
            }

            $score =
                $this
                    ->shiftTolerantSimilarity(
                        $candidate,
                        $sample
                    );

            if ($score >= -0.5) {
                $scores[] = $score;
            }
        }

        if (! $scores) {
            return -1.0;
        }

        rsort(
            $scores,
            SORT_NUMERIC
        );

        $best =
            $scores[0];

        $support =
            $scores[
                min(
                    1,
                    count($scores) - 1
                )
            ];

        $average =
            is_array(
                $stored['average']
                ?? null
            )
                ? $this
                    ->shiftTolerantSimilarity(
                        $candidate,
                        $stored['average']
                    )
                : $support;

        if ($average < -0.5) {
            $average = $support;
        }

        return (
            $best * 0.82
            + $support * 0.13
            + $average * 0.05
        );
    }

    private function shiftTolerantSimilarity(
        array $left,
        array $right
    ): float {
        if (
            ($left['version'] ?? null)
                !== 1
            || ($right['version'] ?? null)
                !== 1
        ) {
            return -1.0;
        }

        $width =
            (int) (
                $left['width']
                ?? 0
            );

        $height =
            (int) (
                $left['height']
                ?? 0
            );

        if (
            $width < 1
            || $height < 1
            || $width
                !== (int) (
                    $right['width']
                    ?? 0
                )
            || $height
                !== (int) (
                    $right['height']
                    ?? 0
                )
        ) {
            return -1.0;
        }

        $best = -1.0;

        for (
            $shiftY = -4;
            $shiftY <= 4;
            $shiftY++
        ) {
            for (
                $shiftX = -4;
                $shiftX <= 4;
                $shiftX++
            ) {
                $gray =
                    $this
                        ->shiftedCosineSimilarity(
                            $left['gray']
                                ?? [],
                            $right['gray']
                                ?? [],
                            $width,
                            $height,
                            $shiftX,
                            $shiftY
                        );

                $edge =
                    $this
                        ->shiftedCosineSimilarity(
                            $left['edge']
                                ?? [],
                            $right['edge']
                                ?? [],
                            $width,
                            $height,
                            $shiftX,
                            $shiftY
                        );

                if (
                    $gray < -0.5
                    || $edge < -0.5
                ) {
                    continue;
                }

                $penalty =
                    (
                        abs($shiftX)
                        + abs($shiftY)
                    )
                    * 0.0025;

                $score =
                    (
                        $gray * 0.40
                        + $edge * 0.60
                    )
                    - $penalty;

                $best =
                    max(
                        $best,
                        $score
                    );
            }
        }

        return $best;
    }

    private function shiftedCosineSimilarity(
        array $left,
        array $right,
        int $width,
        int $height,
        int $shiftX,
        int $shiftY
    ): float {
        if (
            count($left)
                !== $width * $height
            || count($right)
                !== $width * $height
        ) {
            return -1.0;
        }

        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;
        $samples = 0;

        for (
            $y = 0;
            $y < $height;
            $y++
        ) {
            $otherY =
                $y + $shiftY;

            if (
                $otherY < 0
                || $otherY
                    >= $height
            ) {
                continue;
            }

            for (
                $x = 0;
                $x < $width;
                $x++
            ) {
                $otherX =
                    $x + $shiftX;

                if (
                    $otherX < 0
                    || $otherX
                        >= $width
                ) {
                    continue;
                }

                $a =
                    (float) $left[
                        $y * $width
                        + $x
                    ];

                $b =
                    (float) $right[
                        $otherY * $width
                        + $otherX
                    ];

                $dot +=
                    $a * $b;

                $leftNorm +=
                    $a * $a;

                $rightNorm +=
                    $b * $b;

                $samples++;
            }
        }

        if (
            $samples
                < (
                    $width
                    * $height
                    * 0.70
                )
            || $leftNorm <= 0
            || $rightNorm <= 0
        ) {
            return -1.0;
        }

        return $dot
            / (
                sqrt($leftNorm)
                * sqrt($rightNorm)
            );
    }

    private function signatureSimilarity(
        array $left,
        array $right
    ): float {
        if (
            ($left['version'] ?? null)
                !== 1
            || ($right['version'] ?? null)
                !== 1
        ) {
            return -1.0;
        }

        $gray =
            $this->cosineSimilarity(
                $left['gray'] ?? [],
                $right['gray'] ?? []
            );

        $edge =
            $this->cosineSimilarity(
                $left['edge'] ?? [],
                $right['edge'] ?? []
            );

        if (
            $gray < -0.5
            || $edge < -0.5
        ) {
            return -1.0;
        }

        return (
            $gray * 0.40
            + $edge * 0.60
        );
    }

    private function cosineSimilarity(
        array $left,
        array $right
    ): float {
        if (
            ! $left
            || count($left)
                !== count($right)
        ) {
            return -1.0;
        }

        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;

        foreach (
            $left as $index => $value
        ) {
            $a =
                (float) $value;

            $b =
                (float) $right[$index];

            $dot +=
                $a * $b;

            $leftNorm +=
                $a * $a;

            $rightNorm +=
                $b * $b;
        }

        if (
            $leftNorm <= 0
            || $rightNorm <= 0
        ) {
            return -1.0;
        }

        return $dot
            / (
                sqrt($leftNorm)
                * sqrt($rightNorm)
            );
    }
}
