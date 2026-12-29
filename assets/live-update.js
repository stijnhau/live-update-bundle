/*
 * Browser side of stijnhau/live-update-bundle: listens to the hub and hands every update to the page.
 *
 *     import { listen } from '@stijnhau/live-update-bundle/live-update.js';
 *     const stop = listen(url, {                   // live_update_url(), null: live updates are off
 *         onUpdate: (data) => {},                  // what the app published
 *         onOpen: (again) => {},                   // again: after a break, so updates may have been missed
 *         onDrop: () => {},                        // e.g. go back to polling
 *     });
 *
 * EventSource reconnects by itself when a connection drops, but gives up for good when the answer is an error,
 * such as the proxy's 502 while the hub restarts. This tries again, ever less often: after 12 hours the cookie
 * has expired, and only loading the page again helps.
 */
const FIRST_RETRY = 2000;
const LAST_RETRY = 5 * 60 * 1000;

export function listen(url, { onUpdate = () => {}, onOpen = () => {}, onDrop = () => {} } = {}) {
    if (!url || !('EventSource' in globalThis)) {
        return () => {};
    }

    let source;
    let timer;
    let retry = FIRST_RETRY;
    let connected = false;
    let opened = false;

    const connect = () => {
        source = new EventSource(url, { withCredentials: true });
        source.onopen = () => {
            const again = opened;
            retry = FIRST_RETRY;
            connected = opened = true;
            onOpen(again);
        };
        source.onmessage = (event) => {
            let data;
            try {
                data = JSON.parse(event.data);
            } catch {
                return;
            }
            onUpdate(data);
        };
        source.onerror = () => {
            if (connected) {
                connected = false;
                onDrop();
            }
            if (source.readyState === EventSource.CLOSED) {
                // Spread out: after a restart every open page would come back at once.
                timer = setTimeout(connect, retry * (0.5 + Math.random()));
                retry = Math.min(retry * 2, LAST_RETRY);
            }
        };
    };
    connect();

    return () => {
        clearTimeout(timer);
        source.close();
    };
}
