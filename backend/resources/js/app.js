/*
 * Wishlist (docs/prompts/wishlist-share.md): one list for every heart on the page and the header count.
 * The page gives the saved product ids in <script type="application/json" id="kh-wishlist">; pressing a heart asks
 * the server to save or remove the product and updates every heart at once.
 */
function readSaved() {
    try {
        const el = document.getElementById('kh-wishlist');
        const ids = el ? JSON.parse(el.textContent || '[]') : [];

        return Array.isArray(ids) ? ids.map(Number) : [];
    } catch {
        return [];
    }
}

function wishlistStore() {
    return {
        ids: readSaved(),
        busy: [],
        has(id) {
            return this.ids.includes(Number(id));
        },
        async toggle(id) {
            id = Number(id);
            if (this.busy.includes(id)) {
                return;
            }
            this.busy.push(id);
            try {
                const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const response = await fetch(`/wishlist/${id}`, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (response.status === 419) {
                    window.location.reload();

                    return;
                }
                if (!response.ok) {
                    return;
                }
                const data = await response.json();
                this.ids = data.saved ? [...new Set([id, ...this.ids])] : this.ids.filter((x) => x !== id);
                if (data.full) {
                    window.alert('Your wishlist is full. Remove something to save this.');
                }
                window.dispatchEvent(new CustomEvent('wishlist-changed', { detail: { id, saved: data.saved } }));
            } finally {
                this.busy = this.busy.filter((x) => x !== id);
            }
        },
    };
}

function registerWishlist(Alpine) {
    if (!Alpine.store('wishlist')) {
        Alpine.store('wishlist', wishlistStore());
    }

    Alpine.data('barcodeScanner', (onDetected) => ({
        scannerOpen: false,
        error: '',
        stream: null,
        detector: null,
        frame: null,
        scanning: false,
        starting: false,
        attempt: 0,
        startupTimer: null,
        async start() {
            this.stop();
            const attempt = this.attempt;
            this.error = '';
            if (!navigator.mediaDevices?.getUserMedia || !window.BarcodeDetector) {
                this.error = 'Camera scanning is not available in this browser. Enter the barcode below.';

                return;
            }

            this.starting = true;
            this.startupTimer = window.setTimeout(() => {
                this.stop();
                this.error = 'The camera did not start. Check the camera permission prompt or enter the barcode below.';
            }, 15000);
            try {
                const supported = await window.BarcodeDetector.getSupportedFormats();
                if (attempt !== this.attempt) return;
                const formats = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'itf']
                    .filter((format) => supported.includes(format));
                if (formats.length === 0) {
                    this.error = 'This camera cannot scan product barcodes. Enter the barcode below.';

                    return;
                }

                this.detector = new window.BarcodeDetector({ formats });
                const stream = await navigator.mediaDevices.getUserMedia({
                    audio: false,
                    video: { facingMode: { ideal: 'environment' } },
                });
                if (attempt !== this.attempt) {
                    stream.getTracks().forEach((track) => track.stop());
                    return;
                }
                this.stream = stream;
                const video = this.$refs.video;
                video.srcObject = this.stream;
                await video.play();
                if (attempt !== this.attempt) return;
                this.scanning = true;
                this.detectNextFrame(attempt);
            } catch (error) {
                if (attempt !== this.attempt) return;
                this.error = error?.name === 'NotAllowedError'
                    ? 'Allow camera access in your browser settings, or enter the barcode below.'
                    : error?.name === 'NotFoundError'
                    ? 'No camera was found. Enter the barcode below.'
                    : 'Could not start the camera. Enter the barcode below.';
                this.stop();
            } finally {
                if (attempt === this.attempt) {
                    window.clearTimeout(this.startupTimer);
                    this.startupTimer = null;
                    this.starting = false;
                }
            }
        },
        async detectNextFrame(attempt) {
            if (!this.scanning || attempt !== this.attempt) {
                return;
            }

            try {
                const codes = await this.detector.detect(this.$refs.video);
                if (attempt !== this.attempt) return;
                if (codes.length > 0 && codes[0].rawValue) {
                    const value = codes[0].rawValue.trim();
                    this.close();
                    onDetected(value);

                    return;
                }
            } catch {
                // The camera may need a few frames before the barcode is in focus.
            }

            if (attempt === this.attempt) {
                this.frame = window.requestAnimationFrame(() => this.detectNextFrame(attempt));
            }
        },
        close() {
            this.scannerOpen = false;
            this.stop();
        },
        stop() {
            this.attempt++;
            window.clearTimeout(this.startupTimer);
            this.startupTimer = null;
            this.starting = false;
            this.scanning = false;
            if (this.frame !== null) {
                window.cancelAnimationFrame(this.frame);
                this.frame = null;
            }
            this.stream?.getTracks().forEach((track) => track.stop());
            this.stream = null;
            if (this.$refs.video) {
                this.$refs.video.srcObject = null;
            }
        },
        destroy() {
            this.stop();
        },
    }));
}

if (window.Alpine) {
    registerWishlist(window.Alpine);
} else {
    document.addEventListener('alpine:init', () => registerWishlist(window.Alpine));
}

// After a wire:navigate page change (or signing in), take the list the new page brought
document.addEventListener('livewire:navigated', () => {
    if (window.Alpine?.store('wishlist')) {
        window.Alpine.store('wishlist').ids = readSaved();
    }
});
