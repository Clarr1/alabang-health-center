export default ({
    createReader = async () => (await import('./queue-qr-reader')).default(),
    mediaDevices = () => navigator.mediaDevices,
    secureContext = () => globalThis.isSecureContext,
    cameraAllowed = () => {
        const policy = globalThis.document?.permissionsPolicy || globalThis.document?.featurePolicy;
        return policy?.allowsFeature('camera') !== false;
    },
} = {}) => {
    let stream = null;
    let controls = null;
    let pendingStart = null;
    let destroyed = false;

    return {
        payload: '',
        busy: false,
        starting: false,
        scanning: false,
        message: '',
        cameraError: '',
        cameras: [],
        selectedCamera: '',
        generation: 0,

        async submit(value = this.payload) {
            if (destroyed || this.busy || !value) {
                return;
            }

            this.busy = true;
            this.stop();
            this.message = 'Identifying Patient';
            try {
                const found = await this.$wire.scanQr(value);
                if (found === true && !destroyed) {
                    this.$dispatch('patient-qr-found');
                }
                this.message = '';
                this.payload = '';
            } catch {
                this.message = 'Patient identification failed. Please scan the QR code again.';
            } finally {
                this.busy = false;
                if (!destroyed) {
                    this.$refs.payload.focus();
                }
            }
        },

        async start() {
            if (destroyed || this.busy || this.starting || this.scanning) {
                return;
            }

            this.stop();
            const generation = this.generation;
            this.starting = true;
            this.message = 'Requesting Camera Permission';
            this.cameraError = '';

            // Serialize pending permission and video setup before opening another stream.
            const previousStart = pendingStart;
            const startSession = async () => {
                await previousStart;
                if (generation !== this.generation || destroyed) {
                    return;
                }

                let sessionStream = null;
                let phase = 'access';
                try {
                    if (secureContext() === false) {
                        throw Object.assign(new Error(), { name: 'InsecureOriginError' });
                    }
                    if (!cameraAllowed()) {
                        throw Object.assign(new Error(), { name: 'CameraPolicyError' });
                    }
                    const devices = mediaDevices();
                    if (typeof devices?.getUserMedia !== 'function') {
                        throw Object.assign(new Error(), { name: 'UnsupportedCameraError' });
                    }
                    sessionStream = await devices.getUserMedia({
                        video: {
                            width: { ideal: 1280 },
                            height: { ideal: 720 },
                            ...(this.selectedCamera
                                ? { deviceId: { exact: this.selectedCamera } }
                                : { facingMode: { ideal: 'environment' } }),
                        },
                        audio: false,
                    });
                    if (generation !== this.generation || destroyed) {
                        sessionStream.getTracks().forEach(track => track.stop());
                        return;
                    }
                    stream = sessionStream;

                    try {
                        const availableDevices = await devices.enumerateDevices();
                        if (generation !== this.generation || destroyed) {
                            return;
                        }
                        this.cameras = availableDevices.filter(device => device.kind === 'videoinput' && device.deviceId)
                            .map((device, index) => ({ id: device.deviceId, label: device.label || `Camera ${index + 1}` }));
                        this.selectedCamera = stream.getVideoTracks()[0]?.getSettings().deviceId || this.selectedCamera;
                    } catch {
                        // Scanning can continue when the browser hides the device list.
                    }

                    if (generation !== this.generation || destroyed) {
                        return;
                    }

                    phase = 'initialization';
                    const reader = await createReader();
                    if (generation !== this.generation || destroyed) {
                        return;
                    }
                    this.scanning = true;
                    this.message = 'Scanning';
                    const sessionControls = await reader.decodeFromStream(sessionStream, this.$refs.video, (result, error, callbackControls) => {
                        if (generation !== this.generation || destroyed) {
                            callbackControls.stop();
                            return;
                        }
                        if (result) {
                            if (this.busy) {
                                return;
                            }
                            controls = callbackControls;
                            this.message = 'QR Code Detected';
                            void this.submit(result.getText());
                        } else if (error && !['NotFoundException', 'ChecksumException', 'FormatException'].includes(error.getKind?.())) {
                            controls = callbackControls;
                            this.failCamera(error);
                        }
                    });
                    if (generation !== this.generation || destroyed) {
                        sessionControls.stop();
                    } else {
                        controls = sessionControls;
                    }
                } catch (error) {
                    sessionStream?.getTracks().forEach(track => track.stop());
                    if (generation === this.generation && !destroyed) {
                        this.failCamera(error, phase);
                    }
                } finally {
                    if (generation === this.generation) {
                        this.starting = false;
                    }
                }
            };
            pendingStart = startSession();
            await pendingStart;
        },

        failCamera(error, phase = 'decoding') {
            this.stop();
            this.message = 'Camera Error';
            this.cameraError = {
                InsecureOriginError: 'This page is an insecure origin. Open this site over trusted HTTPS before requesting camera access.',
                UnsupportedCameraError: 'Camera capture is unsupported or disabled in this browser. Use an up-to-date browser with camera support or the QR reader input.',
                CameraPolicyError: "Camera access is blocked by this page's Permissions Policy. Open the scanner directly or ask the site administrator to allow camera access.",
                NotAllowedError: 'Camera permission was denied or blocked. Allow camera access in browser site settings and Windows camera privacy settings, then start again.',
                SecurityError: 'Camera access is disabled by browser or document security settings. Check those settings or contact the site administrator.',
                NotFoundError: 'No camera was found. Connect a webcam or use the QR reader input.',
                NotReadableError: 'The camera is unavailable or in use by another application. Close that application and try again.',
                OverconstrainedError: 'The selected camera is no longer available. Choose another camera or the rear camera preference.',
                InvalidStateError: 'The page is no longer active. Return to the scanner page and start again.',
                AbortError: 'Camera initialization was interrupted. Stop the scanner and try again.',
            }[error?.name] || (phase === 'access' ? 'Camera access failed.' : 'Camera initialization or decoding failed.');
            if (error?.message) {
                this.cameraError += ` Reason: ${error.name || 'Error'}: ${error.message}`;
            }
        },

        async changeCamera() {
            const restart = this.scanning || this.starting;
            this.stop();
            if (restart) {
                await this.start();
            }
        },

        stop() {
            this.generation++;
            controls?.stop();
            controls = null;
            stream?.getTracks().forEach(track => track.stop());
            stream = null;
            if (this.$refs.video) {
                this.$refs.video.srcObject = null;
            }
            this.starting = false;
            this.scanning = false;
            this.message = '';
            this.cameraError = '';
        },

        destroy() {
            destroyed = true;
            this.stop();
        },
    };
};
