import { onBeforeUnmount } from 'vue';
import { request } from '@/Utils/http.js';

/**
 * Follows the queued reading of an upload: asks for its progress every two
 * seconds while it runs and hands each answer to `onUpdate`, then stops.
 * Polls stop with the page.
 */
export function useExtractionPoller() {
    const timers = new Map();

    const poll = (id, onUpdate) => {
        clearTimeout(timers.get(id));

        const tick = async () => {
            const result = await request('GET', `/hge/uploads/${id}/progress`);

            if (result.ok) {
                onUpdate(result.data);

                if (result.data.state === 'running') {
                    timers.set(id, setTimeout(tick, 2000));
                }
            }
        };

        tick();
    };

    onBeforeUnmount(() => timers.forEach((timer) => clearTimeout(timer)));

    return { poll };
}
