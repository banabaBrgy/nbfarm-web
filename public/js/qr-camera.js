window.NbFarmQr = (function () {
    function libraryReady() {
        return typeof Html5Qrcode !== 'undefined';
    }

    function isVirtualCamera(label) {
        return /obs|virtual|snap camera|manycam|droidcam|iriun|nvidia broadcast|xsplit|ndi/i.test(label || '');
    }

    function pickPreferredCamera(cameras) {
        const list = Array.isArray(cameras) ? cameras : [];
        const real = list.filter((camera) => !isVirtualCamera(camera.label));
        const pool = real.length ? real : list;
        const rear = pool.find((camera) => /back|rear|environment/i.test(camera.label || ''));

        return rear || pool[0] || list[0] || null;
    }

    function uniqueAttempts(attempts) {
        const seen = new Set();
        const out = [];

        attempts.forEach((attempt) => {
            const key = typeof attempt === 'string' ? attempt : JSON.stringify(attempt);
            if (seen.has(key)) {
                return;
            }
            seen.add(key);
            out.push(attempt);
        });

        return out;
    }

    const nativeStops = new WeakMap();

    function watchWithBarcodeDetector(elementId, onSuccess) {
        if (typeof window.BarcodeDetector !== 'function') {
            return function () {};
        }

        let detector;
        try {
            detector = new window.BarcodeDetector({ formats: ['qr_code'] });
        } catch (_error) {
            return function () {};
        }

        const root = document.getElementById(elementId);
        const video = root ? root.querySelector('video') : null;
        if (!video) {
            return function () {};
        }

        let stopped = false;
        let timer = 0;

        const tick = async () => {
            if (stopped) {
                return;
            }

            if (video.readyState >= 2 && video.videoWidth > 0) {
                try {
                    const codes = await detector.detect(video);
                    const value = codes && codes[0] && codes[0].rawValue;
                    if (value) {
                        onSuccess(String(value));
                    }
                } catch (_error) {
                    // A single frame can fail while the camera is still warming up.
                }
            }

            if (!stopped) {
                timer = window.setTimeout(tick, 200);
            }
        };

        timer = window.setTimeout(tick, 300);

        return function stop() {
            stopped = true;
            window.clearTimeout(timer);
        };
    }

    async function resetScanner(scanner) {
        if (!scanner) {
            return;
        }

        const stopNative = nativeStops.get(scanner);
        if (stopNative) {
            stopNative();
            nativeStops.delete(scanner);
        }

        try {
            await scanner.stop();
        } catch (_error) {
            // Already stopped.
        }

        try {
            await scanner.clear();
        } catch (_error) {
            // Nothing to clear.
        }
    }

    async function start(elementId, onSuccess, existingScanner) {
        if (!libraryReady()) {
            throw new Error('QR library failed to load');
        }

        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));

        const cameras = await Html5Qrcode.getCameras().catch(() => []);
        const preferred = pickPreferredCamera(cameras);
        const attempts = uniqueAttempts([
            preferred ? preferred.id : null,
            { facingMode: 'environment' },
            { facingMode: 'user' },
        ].filter(Boolean));

        // Scan the whole camera frame. A center box clips the QR corners
        // when the label fills the viewfinder, so the preview stays on and
        // the code is never decoded.
        const config = {
            fps: 10,
        };

        let scanner = existingScanner || new Html5Qrcode(elementId);
        let lastError = new Error('Could not start camera');

        for (const cameraId of attempts) {
            try {
                await scanner.start(cameraId, config, onSuccess);
                nativeStops.set(scanner, watchWithBarcodeDetector(elementId, onSuccess));
                return scanner;
            } catch (error) {
                lastError = error;
                await resetScanner(scanner);
                scanner = new Html5Qrcode(elementId);
            }
        }

        throw lastError;
    }

    function isSvgFile(file) {
        return /\.svg$/i.test(file.name || '')
            || String(file.type || '').toLowerCase().indexOf('svg') !== -1;
    }

    function loadImageFromUrl(url) {
        return new Promise((resolve, reject) => {
            const image = new Image();
            image.onload = () => resolve(image);
            image.onerror = () => reject(new Error('Could not read that image'));
            image.src = url;
        });
    }

    async function fileToImage(file) {
        let blob = file;

        if (isSvgFile(file)) {
            let svg = await file.text();
            if (!/\swidth\s*=/i.test(svg)) {
                svg = svg.replace(/<svg\b/i, '<svg width="640" height="640"');
            }
            blob = new Blob([svg], { type: 'image/svg+xml;charset=utf-8' });
        }

        const url = URL.createObjectURL(blob);

        try {
            return await loadImageFromUrl(url);
        } finally {
            URL.revokeObjectURL(url);
        }
    }

    function drawQrCanvas(image, size) {
        const canvas = document.createElement('canvas');
        canvas.width = size;
        canvas.height = size;
        const context = canvas.getContext('2d');
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, size, size);

        const sourceWidth = image.naturalWidth || image.width || size;
        const sourceHeight = image.naturalHeight || image.height || size;
        const scale = Math.min(size / sourceWidth, size / sourceHeight);
        const width = Math.max(1, sourceWidth * scale);
        const height = Math.max(1, sourceHeight * scale);

        context.imageSmoothingEnabled = false;
        context.drawImage(image, (size - width) / 2, (size - height) / 2, width, height);

        return canvas;
    }

    function canvasToPngFile(canvas, name) {
        return new Promise((resolve, reject) => {
            canvas.toBlob((blob) => {
                if (!blob) {
                    reject(new Error('Could not convert that image'));
                    return;
                }

                resolve(new File(
                    [blob],
                    String(name || 'qr').replace(/\.[^.]+$/, '') + '.png',
                    { type: 'image/png' }
                ));
            }, 'image/png');
        });
    }

    async function detectNativeQr(canvas) {
        if (typeof window.BarcodeDetector !== 'function') {
            return null;
        }

        try {
            const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
            const codes = await detector.detect(canvas);
            const value = codes && codes[0] && codes[0].rawValue;

            return value ? String(value) : null;
        } catch (_error) {
            return null;
        }
    }

    async function scanFile(elementId, file) {
        if (!libraryReady()) {
            throw new Error('QR library failed to load');
        }

        const image = await fileToImage(file);
        let lastError = new Error('No QR code found');

        for (const size of [800, 400, 1200]) {
            const canvas = drawQrCanvas(image, size);
            const nativeValue = await detectNativeQr(canvas);
            if (nativeValue) {
                return nativeValue;
            }

            const png = await canvasToPngFile(canvas, file.name);
            const scanner = new Html5Qrcode(elementId);

            try {
                return await scanner.scanFile(png, false);
            } catch (error) {
                lastError = error;
            } finally {
                await resetScanner(scanner);
            }
        }

        throw lastError;
    }

    return {
        libraryReady,
        pickPreferredCamera,
        start,
        scanFile,
        resetScanner,
    };
})();
