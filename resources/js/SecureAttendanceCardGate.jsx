import {
    useCallback,
    useEffect,
    useRef,
    useState,
} from 'react';

function sleep(milliseconds) {
    return new Promise((resolve) => {
        window.setTimeout(
            resolve,
            milliseconds
        );
    });
}

export default function SecureAttendanceCardGate({
    loginScope,
    email,
    setEmail,
    password,
    setPassword,
    onLogin,
    onTemporaryLogin,
    speakAttendanceMessage,
    requestAuth,
    refreshCsrf,
}) {
    const [stage, setStage] =
        useState('scan');

    const [busy, setBusy] =
        useState(false);

    const [cameraActive, setCameraActive] =
        useState(false);

    const [setupMode, setSetupMode] =
        useState(false);

    const [agent, setAgent] =
        useState(null);

    const [hasPasskey, setHasPasskey] =
        useState(false);

    const [progress, setProgress] =
        useState('');

    const [notice, setNotice] =
        useState('');

    const [error, setError] =
        useState('');

    // TASK_74AH: Email OTP after card/Windows Hello verification.
    const [cardOtpPending, setCardOtpPending] = useState(null);
    const [cardOtpCode, setCardOtpCode] = useState('');


    const videoRef =
        useRef(null);

    const canvasRef =
        useRef(null);

    const streamRef =
        useRef(null);

    const runRef =
        useRef(0);

    const stopCamera =
        useCallback((invalidateRun = true) => {
            if (invalidateRun) {
                runRef.current += 1;
            }

            const stream =
                streamRef.current;

            streamRef.current = null;

            if (stream) {
                stream
                    .getTracks()
                    .forEach(
                        (track) =>
                            track.stop()
                    );
            }

            if (videoRef.current) {
                try {
                    videoRef.current.pause();
                } catch {
                }

                videoRef.current.srcObject =
                    null;
            }

            setCameraActive(false);
        }, []);

    useEffect(() => {
        return () => {
            stopCamera();

            import('@laravel/passkeys')
                .then(
                    ({ Passkeys }) =>
                        Passkeys.cancel()
                )
                .catch(() => null);
        };
    }, [stopCamera]);

    const secureRequest =
        useCallback(
            async (
                endpoint,
                data
            ) => {
                await refreshCsrf()
                    .catch(() => null);

                return requestAuth(
                    endpoint,
                    data
                );
            },
            [
                refreshCsrf,
                requestAuth,
            ]
        );

    const openCamera =
        useCallback(async () => {
            // RR_CARD_SCAN_RUN_GUARD_FIX_V1
            stopCamera(false);

            if (
                !navigator.mediaDevices
                || typeof navigator
                    .mediaDevices
                    .getUserMedia
                    !== 'function'
            ) {
                throw new Error(
                    'Camera access is not supported by this browser.'
                );
            }

            setCameraActive(true);

            let video = null;
            let canvas = null;

            for (
                let attempt = 0;
                attempt < 30;
                attempt += 1
            ) {
                await sleep(50);

                video =
                    videoRef.current;

                canvas =
                    canvasRef.current;

                if (
                    video
                    && canvas
                ) {
                    break;
                }
            }

            if (
                !video
                || !canvas
            ) {
                setCameraActive(false);

                throw new Error(
                    'Camera preview could not be prepared.'
                );
            }

            let stream = null;

            try {
                stream =
                    await navigator
                        .mediaDevices
                        .getUserMedia({
                            video: {
                                width: {
                                    ideal: 1280,
                                },

                                height: {
                                    ideal: 720,
                                },

                                facingMode: {
                                    ideal:
                                        'environment',
                                },
                            },

                            audio: false,
                        });

                streamRef.current =
                    stream;

                video.srcObject =
                    stream;

                await video.play();

                for (
                    let attempt = 0;
                    attempt < 30;
                    attempt += 1
                ) {
                    if (
                        video.videoWidth >= 320
                        && video.videoHeight >= 240
                    ) {
                        return;
                    }

                    await sleep(60);
                }

                throw new Error(
                    'Camera image is not ready.'
                );
            } catch (exception) {
                if (stream) {
                    stream
                        .getTracks()
                        .forEach(
                            (track) =>
                                track.stop()
                        );
                }

                streamRef.current =
                    null;

                setCameraActive(false);

                throw exception;
            }
        }, [stopCamera]);

    const captureCard =
        useCallback(() => {
            const video =
                videoRef.current;

            const canvas =
                canvasRef.current;

            if (
                !video
                || !canvas
                || video.videoWidth < 320
                || video.videoHeight < 240
            ) {
                throw new Error(
                    'Camera image is not ready.'
                );
            }

            const cardRatio =
                32 / 51;

            let sourceHeight =
                Math.floor(
                    video.videoHeight
                    * 0.84
                );

            let sourceWidth =
                Math.floor(
                    sourceHeight
                    * cardRatio
                );

            if (
                sourceWidth
                > video.videoWidth * 0.9
            ) {
                sourceWidth =
                    Math.floor(
                        video.videoWidth
                        * 0.82
                    );

                sourceHeight =
                    Math.floor(
                        sourceWidth
                        / cardRatio
                    );
            }

            const sourceX =
                Math.floor(
                    (
                        video.videoWidth
                        - sourceWidth
                    ) / 2
                );

            const sourceY =
                Math.floor(
                    (
                        video.videoHeight
                        - sourceHeight
                    ) / 2
                );

            canvas.width = 480;
            canvas.height = 765;

            const context =
                canvas.getContext(
                    '2d',
                    {
                        alpha: false,
                    }
                );

            if (!context) {
                throw new Error(
                    'Card image processor could not start.'
                );
            }

            context.drawImage(
                video,
                sourceX,
                sourceY,
                sourceWidth,
                sourceHeight,
                0,
                0,
                canvas.width,
                canvas.height
            );

            return canvas.toDataURL(
                'image/jpeg',
                0.78
            );
        }, []);

    const getPasskeys =
        useCallback(async () => {
            const {
                Passkeys,
            } =
                await import(
                    '@laravel/passkeys'
                );

            if (
                !Passkeys
                || !Passkeys.isSupported()
            ) {
                throw new Error(
                    'Windows Hello is not supported by this browser.'
                );
            }

            if (
                typeof PublicKeyCredential
                    !== 'undefined'
                && typeof PublicKeyCredential
                    .isUserVerifyingPlatformAuthenticatorAvailable
                    === 'function'
            ) {
                const available =
                    await PublicKeyCredential
                        .isUserVerifyingPlatformAuthenticatorAvailable();

                if (!available) {
                    throw new Error(
                        'Windows Hello is not available on this laptop.'
                    );
                }
            }

            return Passkeys;
        }, []);

    const verifyHello =
        useCallback(async () => {
            await refreshCsrf()
                .catch(() => null);

            const Passkeys =
                await getPasskeys();

            return Passkeys.verify({
                routes: {
                    options:
                        '/auth/attendance/passkey/verify/options',

                    submit:
                        '/auth/attendance/passkey/verify',
                },
            });
        }, [
            getPasskeys,
            refreshCsrf,
        ]);

    const registerHello =
        useCallback(
            async (employee) => {
                await refreshCsrf()
                    .catch(() => null);

                const Passkeys =
                    await getPasskeys();

                return Passkeys.register({
                    name:
                        `RR Travels ${employee?.employee_code || employee?.name || 'Employee'} Windows Hello`,

                    routes: {
                        options:
                            '/auth/attendance/passkey/register/options',

                        submit:
                            '/auth/attendance/passkey/register',
                    },
                });
            },
            [
                getPasskeys,
                refreshCsrf,
            ]
        );

    const finishLogin =
        useCallback(
            async ({
                employee,
                unlockToken,
                passwordValue = '',
                otpVerified = false,
            }) => {
                if (
                    !employee?.email
                    || !unlockToken
                ) {
                    throw new Error(
                        'Secure login token could not be prepared.'
                    );
                }

                if (!otpVerified) {
                    await refreshCsrf().catch(() => null);

                    const challenge = await requestAuth(
                        '/auth/login/otp/start',
                        {
                            email: employee.email,
                            password: passwordValue,
                            scope: loginScope,
                            attendance_unlock_token: unlockToken,
                        }
                    );

                    if (challenge?.otp_required === true) {
                        setCardOtpPending({
                            employee,
                            unlockToken,
                            passwordValue,
                        });
                        setCardOtpCode('');
                        setError('');
                        setNotice(
                            'Enter the 6-digit code sent to your email.'
                        );
                        setProgress('');
                        setStage('otp');
                        setBusy(false);
                        return;
                    }

                    if (challenge?.otp_required !== false) {
                        throw new Error(
                            'Email verification could not start.'
                        );
                    }
                }

                setBusy(true);
                setStage('unlocking');

                setProgress(
                    'Identity verified. Completing attendance...'
                );

                await refreshCsrf()
                    .catch(() => null);

                const payload =
                    await requestAuth(
                        '/auth/login',
                        {
                            email:
                                employee.email,

                            password:
                                passwordValue,

                            scope:
                                loginScope,

                            attendance_unlock_token:
                                unlockToken,
                        }
                    );

                if (!payload?.user) {
                    throw new Error(
                        'CRM login could not be completed.'
                    );
                }

                const message =
                    payload.attendance
                        ?.message
                    || 'Your verification and attendance have been completed successfully. CRM access is now unlocked.';

                setStage('success');
                setProgress('');
                setError('');
                setNotice(message);

                speakAttendanceMessage(
                    message
                );

                await sleep(850);

                setPassword('');

                onLogin(
                    payload.user
                );

                const redirectTo =
                    payload.redirect_to
                    || '/';

                if (
                    redirectTo
                    !== window.location.pathname
                ) {
                    window.history
                        .replaceState(
                            {},
                            '',
                            redirectTo
                        );
                }

                window.dispatchEvent(
                    new Event(
                        'crm-route-changed'
                    )
                );
            },
            [
                loginScope,
                onLogin,
                refreshCsrf,
                requestAuth,
                setPassword,
                speakAttendanceMessage,
            ]
        );

    // TASK_74AH: Verify the email code before final attendance login.
    const verifyCardOtp = useCallback(async () => {
        if (!cardOtpPending || busy) return;

        if (!/^\d{6}$/.test(cardOtpCode)) {
            setError('Enter the complete 6-digit code.');
            return;
        }

        let accepted = false;
        setBusy(true);
        setError('');

        try {
            await refreshCsrf().catch(() => null);

            const verified = await requestAuth(
                '/auth/login/otp/verify',
                { code: cardOtpCode }
            );

            if (!verified?.otp_verified) {
                throw new Error('Email verification failed.');
            }

            accepted = true;

            await finishLogin({
                ...cardOtpPending,
                otpVerified: true,
            });

            setCardOtpPending(null);
            setCardOtpCode('');
        } catch (exception) {
            setError(
                exception?.message || 'Verification failed.'
            );

            if (accepted) {
                setCardOtpPending(null);
                setCardOtpCode('');
                setStage('scan');
                setNotice(
                    'Login could not finish. Verify your card again.'
                );
            }
        } finally {
            setBusy(false);
        }
    }, [
        busy,
        cardOtpPending,
        cardOtpCode,
        finishLogin,
        refreshCsrf,
        requestAuth,
    ]);

    const resendCardOtp = useCallback(async () => {
        if (!cardOtpPending || busy) return;

        setBusy(true);
        setError('');

        try {
            await refreshCsrf().catch(() => null);

            const result = await requestAuth(
                '/auth/login/otp/resend',
                {}
            );

            if (!result?.otp_required) {
                throw new Error('Could not resend verification code.');
            }

            setCardOtpCode('');
            setNotice('A new verification code has been sent.');
        } catch (exception) {
            setError(
                exception?.message || 'Resend failed.'
            );
        } finally {
            setBusy(false);
        }
    }, [busy, cardOtpPending, refreshCsrf, requestAuth]);

    const useHelloResponse =
        useCallback(
            async (
                response,
                fallbackEmployee
            ) => {
                if (
                    !response
                        ?.login_unlock_token
                ) {
                    throw new Error(
                        'Windows Hello verification did not return a secure token.'
                    );
                }

                const employee =
                    response.agent
                    || fallbackEmployee;

                setAgent(employee);

                setEmail(
                    String(
                        employee?.email
                        || ''
                    )
                );

                await finishLogin({
                    employee,
                    unlockToken:
                        response
                            .login_unlock_token,
                    passwordValue:
                        '',
                });
            },
            [
                finishLogin,
                setEmail,
            ]
        );

    const scanCard =
        useCallback(async () => {
            const run =
                runRef.current + 1;

            runRef.current = run;

            setBusy(true);
            setSetupMode(false);
            setAgent(null);
            setHasPasskey(false);
            setError('');
            setNotice('');
            setProgress('');
            setStage('scan');

            try {
                await openCamera();

                let matched = null;
                let lastError = null;

                for (
                    let attempt = 1;
                    attempt <= 14;
                    attempt += 1
                ) {
                    if (
                        run
                        !== runRef.current
                    ) {
                        return;
                    }

                    setProgress(
                        `Recognising printed card... ${attempt}/14`
                    );

                    await sleep(
                        attempt === 1
                            ? 700
                            : 500
                    );

                    try {
                        const payload =
                            await secureRequest(
                                '/auth/attendance/card-visual/match',
                                {
                                    image:
                                        captureCard(),

                                    scope:
                                        loginScope,
                                }
                            );

                        if (
                            payload?.matched
                            && payload?.agent
                        ) {
                            matched =
                                payload;

                            break;
                        }
                    } catch (exception) {
                        lastError =
                            exception;
                    }
                }

                if (!matched) {
                    throw new Error(
                        lastError?.message
                        || 'Card was not recognised. If this card has never been registered, use First-time Card Setup.'
                    );
                }

                stopCamera();

                const employee =
                    matched.agent;

                setAgent(employee);

                setEmail(
                    String(
                        employee.email
                        || ''
                    )
                );

                setHasPasskey(
                    Boolean(
                        matched
                            .has_passkey
                    )
                );

                setProgress('');

                setNotice(
                    `Card recognised: ${employee.name} · ${employee.employee_code}`
                );

                speakAttendanceMessage(
                    `Employee card recognised for ${employee.name}.`
                );

                if (
                    !matched.has_passkey
                ) {
                    setStage(
                        'fallback'
                    );

                    setNotice(
                        'Card recognised. Windows Hello has not been registered yet. Use your CRM password or set up Windows Hello.'
                    );

                    return;
                }

                setStage('hello');

                setProgress(
                    'Complete Windows Hello verification...'
                );

                try {
                    const response =
                        await verifyHello();

                    await useHelloResponse(
                        response,
                        employee
                    );
                } catch {
                    setStage(
                        'fallback'
                    );

                    setProgress('');

                    setNotice(
                        'Windows Hello was unavailable or cancelled. Your card is already recognised — use your CRM password to continue.'
                    );
                }
            } catch (exception) {
                stopCamera();

                setStage('failed');
                setProgress('');

                setError(
                    exception.message
                    || 'Employee card could not be recognised.'
                );

                speakAttendanceMessage(
                    'Employee card verification could not be completed. Please try again.'
                );
            } finally {
                setBusy(false);
            }
        }, [
            captureCard,
            loginScope,
            openCamera,
            secureRequest,
            setEmail,
            speakAttendanceMessage,
            stopCamera,
            useHelloResponse,
            verifyHello,
        ]);

    const firstTimeSetup =
        useCallback(async () => {
            const normalizedEmail =
                String(
                    email
                    || ''
                )
                    .trim()
                    .toLowerCase();

            if (
                !normalizedEmail
                || !password
            ) {
                setError(
                    'Enter your CRM email and password first.'
                );

                return;
            }

            /*
             * RR_CARD_SETUP_TWO_STEP_V1
             *
             * First click only opens the camera.
             * Employee positions the full physical card,
             * second click captures the three samples.
             */
            if (!cameraActive) {
                setBusy(true);
                setError('');
                setNotice('');
                setStage('setup');

                try {
                    await openCamera();

                    setProgress(
                        'Camera ready — place the complete printed card inside the blue frame.'
                    );

                    setNotice(
                        'Position the card properly first. When the full card is visible, click Capture 3 Card Samples & Continue.'
                    );
                } catch (exception) {
                    setProgress('');

                    setError(
                        exception.message
                        || 'Camera could not be opened.'
                    );
                } finally {
                    setBusy(false);
                }

                return;
            }

            const run =
                runRef.current + 1;

            runRef.current = run;

            setBusy(true);
            setError('');
            setNotice('');
            setStage('enroll');

            try {
                setProgress(
                    'Hold the card steady — capture starts now...'
                );

                await sleep(1000);

                const images = [];

                for (
                    let sample = 1;
                    sample <= 3;
                    sample += 1
                ) {
                    if (
                        run
                        !== runRef.current
                    ) {
                        return;
                    }

                    setProgress(
                        `Capturing card sample ${sample}/3 — keep the full card steady.`
                    );

                    images.push(
                        captureCard()
                    );

                    if (
                        sample < 3
                    ) {
                        await sleep(600);
                    }
                }

                setProgress(
                    'Registering secure card image...'
                );

                const payload =
                    await secureRequest(
                        '/auth/attendance/card-visual/enroll',
                        {
                            email:
                                normalizedEmail,

                            password,

                            scope:
                                loginScope,

                            images,
                        }
                    );

                if (
                    !payload?.enrolled
                    || !payload?.agent
                ) {
                    throw new Error(
                        'Card registration could not be completed.'
                    );
                }

                stopCamera();

                const employee =
                    payload.agent;

                setAgent(employee);

                setEmail(
                    String(
                        employee.email
                        || ''
                    )
                );

                setHasPasskey(
                    Boolean(
                        payload
                            .has_passkey
                    )
                );

                setNotice(
                    'Printed card registered successfully.'
                );

                let helloResponse =
                    null;

                if (
                    payload.has_passkey
                ) {
                    try {
                        setStage('hello');

                        setProgress(
                            'Checking existing Windows Hello credential...'
                        );

                        helloResponse =
                            await verifyHello();
                    } catch {
                        helloResponse =
                            null;
                    }
                }

                if (!helloResponse) {
                    try {
                        setStage('hello');

                        setProgress(
                            'Set up Windows Hello on this laptop...'
                        );

                        helloResponse =
                            await registerHello(
                                employee
                            );
                    } catch {
                        helloResponse =
                            null;
                    }
                }

                if (
                    helloResponse
                        ?.login_unlock_token
                ) {
                    setHasPasskey(true);

                    await useHelloResponse(
                        helloResponse,
                        employee
                    );

                    return;
                }

                setStage('fallback');
                setProgress('');

                setNotice(
                    'Your card is registered. Windows Hello is unavailable, not configured, or was cancelled. Use your CRM password below.'
                );
            } catch (exception) {
                stopCamera();

                setStage('failed');
                setProgress('');

                setError(
                    exception.message
                    || 'First-time secure card setup could not be completed.'
                );
            } finally {
                setBusy(false);
            }
        }, [
            cameraActive,
            captureCard,
            email,
            loginScope,
            openCamera,
            password,
            registerHello,
            secureRequest,
            setEmail,
            stopCamera,
            useHelloResponse,
            verifyHello,
        ]);

    const passwordFallback =
        useCallback(async () => {
            if (
                !agent
                || !password
            ) {
                setError(
                    'Enter your CRM password.'
                );

                return;
            }

            setBusy(true);
            setError('');

            setProgress(
                'Verifying card + CRM password...'
            );

            try {
                const payload =
                    await secureRequest(
                        '/auth/attendance/password-fallback',
                        {
                            password,
                        }
                    );

                if (
                    !payload?.verified
                    || !payload
                        ?.login_unlock_token
                    || !payload?.agent
                ) {
                    throw new Error(
                        'Password fallback could not be completed.'
                    );
                }

                await finishLogin({
                    employee:
                        payload.agent,

                    unlockToken:
                        payload
                            .login_unlock_token,

                    passwordValue:
                        password,
                });
            } catch (exception) {
                setStage('fallback');
                setProgress('');

                setError(
                    exception.message
                    || 'CRM password could not be verified.'
                );
            } finally {
                setBusy(false);
            }
        }, [
            agent,
            finishLogin,
            password,
            secureRequest,
        ]);

    const beginSetup =
        useCallback(() => {
            stopCamera();

            setAgent(null);
            setHasPasskey(false);
            setSetupMode(true);
            setStage('setup');
            setProgress('');
            setError('');

            setNotice(
                'First-time setup: use your own printed card and your own CRM account.'
            );
        }, [stopCamera]);

    const reset =
        useCallback(() => {
            stopCamera();

            setCardOtpPending(null);
            setCardOtpCode('');
            setAgent(null);
            setHasPasskey(false);
            setSetupMode(false);
            setStage('scan');
            setProgress('');
            setNotice('');
            setError('');
            setPassword('');
        }, [
            setPassword,
            stopCamera,
        ]);

    if (
        stage === 'success'
    ) {
        return (
            <section className="agent-attendance-gate agent-attendance-gate--success rr-secure-attendance">
                <div className="agent-attendance-result">
                    <span className="agent-attendance-success-icon">
                        ✓
                    </span>

                    <strong>
                        CRM Access Unlocked
                    </strong>

                    <p>
                        Card and secure identity verification completed successfully.
                    </p>
                </div>
            </section>
        );
    }

    return (
        <section
            className={
                `agent-attendance-gate rr-secure-attendance rr-secure-attendance--${stage}`
            }
        >
            <div className="agent-attendance-heading">
                <span className="agent-attendance-shield">
                    ✓
                </span>

                <div>
                    <strong>
                        Secure Employee Card Verification
                    </strong>

                    <small>
                        Place the complete printed card inside the frame. The scanner recognises the card image itself — QR and Employee ID text are not required.
                    </small>
                </div>
            </div>

            <div
                className={
                    cameraActive
                        ? 'rr-secure-card-reader active'
                        : 'rr-secure-card-reader'
                }
            >
                {cameraActive ? (
                    <>
                        <video
                            ref={videoRef}
                            className="rr-secure-card-video"
                            autoPlay
                            muted
                            playsInline
                        />

                        <canvas
                            ref={canvasRef}
                            hidden
                        />

                        <div className="rr-secure-card-guide">
                            <span>
                                FULL PRINTED CARD
                            </span>
                        </div>
                    </>
                ) : (
                    <div className="agent-attendance-camera-placeholder rr-secure-card-placeholder">
                        <span className="rr-secure-card-placeholder-frame" />

                        <strong>
                            Printed Employee Card
                        </strong>

                        <small>
                            Keep the full card visible at a comfortable distance from the laptop camera.
                        </small>
                    </div>
                )}
            </div>

            {agent && (
                <div className="rr-secure-employee-match">
                    <span>
                        ✓
                    </span>

                    <div>
                        <strong>
                            {agent.name}
                        </strong>

                        <small>
                            {agent.employee_code}
                        </small>
                    </div>
                </div>
            )}

            {progress && (
                <div className="rr-secure-progress">
                    <span className="rr-secure-progress-dot" />

                    {progress}
                </div>
            )}

            {notice && (
                <div className="rr-secure-notice">
                    {notice}
                </div>
            )}

            {error && (
                <div className="agent-attendance-failed">
                    <strong>
                        Verification Failed
                    </strong>

                    <span>
                        {error}
                    </span>
                </div>
            )}

            {!setupMode
                && !agent
                && (
                    <div className="rr-secure-actions">
                        <button
                            type="button"
                            className="agent-attendance-scan-button"
                            disabled={busy}
                            onClick={scanCard}
                        >
                            {busy
                                ? 'Recognising Card...'
                                : 'Scan Printed Employee Card'}
                        </button>

                        <button
                            type="button"
                            className="rr-secure-secondary-button"
                            disabled={busy}
                            onClick={beginSetup}
                        >
                            First-time Card Setup
                        </button>
                    </div>
                )}

            {setupMode && (
                <div className="rr-secure-setup">
                    <div className="rr-secure-section-copy">
                        <strong>
                            First-time secure setup
                        </strong>

                        <small>
                            Enter your CRM details. The camera will automatically capture 3 samples of your printed card, then Windows Hello will be offered.
                        </small>
                    </div>

                    <label className="field">
                        <span>
                            CRM Email
                        </span>

                        <input
                            type="email"
                            value={email}
                            onChange={(event) =>
                                setEmail(
                                    event.target.value
                                )
                            }
                        />
                    </label>

                    <label className="field">
                        <span>
                            CRM Password
                        </span>

                        <input
                            type="password"
                            value={password}
                            autoComplete="current-password"
                            onChange={(event) =>
                                setPassword(
                                    event.target.value
                                )
                            }
                        />
                    </label>

                    <button
                        type="button"
                        className="agent-attendance-scan-button"
                        disabled={busy}
                        onClick={firstTimeSetup}
                    >
                        {busy
                            ? (
                                cameraActive
                                    ? 'Capturing Card...'
                                    : 'Opening Camera...'
                            )
                            : cameraActive
                                ? 'Capture 3 Card Samples & Continue'
                                : 'Open Camera & Position Card'}
                    </button>

                    <button
                        type="button"
                        className="agent-attendance-text-button"
                        disabled={busy}
                        onClick={reset}
                    >
                        Cancel setup
                    </button>
                </div>
            )}

            {agent
                && stage === 'fallback'
                && (
                    <div className="rr-secure-fallback">
                        <div className="rr-secure-section-copy">
                            <strong>
                                Use CRM Password Instead
                            </strong>

                            <small>
                                The printed card is already recognised. Use password fallback if Windows Hello is not available on this laptop.
                            </small>
                        </div>

                        <label className="field">
                            <span>
                                CRM Password
                            </span>

                            <input
                                type="password"
                                value={password}
                                autoComplete="current-password"
                                onChange={(event) =>
                                    setPassword(
                                        event.target.value
                                    )
                                }
                            />
                        </label>

                        <button
                            type="button"
                            className="agent-attendance-scan-button"
                            disabled={
                                busy
                                || !password
                            }
                            onClick={
                                passwordFallback
                            }
                        >
                            {busy
                                ? 'Verifying Password...'
                                : 'Verify Card + CRM Password'}
                        </button>

                        <button
                            type="button"
                            className="rr-secure-secondary-button"
                            disabled={busy}
                            onClick={beginSetup}
                        >
                            {hasPasskey
                                ? 'Set Up Windows Hello On This Laptop'
                                : 'Set Up Windows Hello'}
                        </button>

                        <button
                            type="button"
                            className="agent-attendance-text-button"
                            disabled={busy}
                            onClick={reset}
                        >
                            Scan card again
                        </button>
                    </div>
                )}

            {stage === 'hello' && (
                <div className="rr-secure-hello">
                    <span className="rr-secure-fingerprint">
                        ◎
                    </span>

                    <div>
                        <strong>
                            Windows Hello
                        </strong>

                        <small>
                            Complete the Windows security prompt on this laptop.
                        </small>
                    </div>
                </div>
            )}

            {stage === 'otp' && cardOtpPending && (
                <div
                    className="rr-secure-card-otp"
                    data-testid="windows-hello-otp-step"
                >
                    <strong>Email verification required</strong>
                    <p>
                        Enter the 6-digit code sent to your registered email
                        before CRM access and attendance are completed.
                    </p>

                    <label>
                        <span>Verification code</span>
                        <input
                            type="text"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            placeholder="000000"
                            value={cardOtpCode}
                            disabled={busy}
                            onChange={(event) =>
                                setCardOtpCode(
                                    event.target.value
                                        .replace(/\D/g, '')
                                        .slice(0, 6)
                                )
                            }
                        />
                    </label>

                    <div className="rr-secure-card-otp-actions">
                        <button
                            type="button"
                            className="rr-secure-secondary-button"
                            disabled={busy || cardOtpCode.length !== 6}
                            onClick={verifyCardOtp}
                        >
                            {busy ? 'Verifying...' : 'Verify Code & Login'}
                        </button>

                        <button
                            type="button"
                            className="agent-attendance-text-button"
                            disabled={busy}
                            onClick={resendCardOtp}
                        >
                            Resend code
                        </button>

                        <button
                            type="button"
                            className="agent-attendance-text-button"
                            disabled={busy}
                            onClick={reset}
                        >
                            Start again
                        </button>
                    </div>
                </div>
            )}

            {stage === 'unlocking' && (
                <div className="rr-secure-hello">
                    <span className="rr-secure-fingerprint">
                        ✓
                    </span>

                    <div>
                        <strong>
                            Identity verified
                        </strong>

                        <small>
                            Recording attendance and opening your CRM...
                        </small>
                    </div>
                </div>
            )}

            {!setupMode
                && stage !== 'unlocking'
                && stage !== 'otp'
                && (
                    <button
                        type="button"
                        className="agent-attendance-temporary"
                        disabled={busy}
                        onClick={() => {
                            stopCamera();
                            onTemporaryLogin();
                        }}
                    >
                        Employee card not issued yet
                    </button>
                )}
        </section>
    );
}
