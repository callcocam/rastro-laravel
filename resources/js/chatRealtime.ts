import type Pusher from 'pusher-js';

/**
 * The visitor's chat in real time: one private channel per conversation, on
 * the central's Reverb. Only a nudge travels ("something changed"); the widget
 * then asks its own endpoint for the messages, as it always did. Any failure
 * (library, network, refused signature) ends as `fallback`, and the widget's
 * polling keeps the chat alive on its own.
 */

export interface ChatRealtimeConfig {
    key: string;
    host: string;
    port: number;
    scheme: string;
    poll_ms_connected: number;
    poll_ms_fallback: number;
}

export type ChatSocketStatus = 'connecting' | 'live' | 'fallback';

export interface ChatSocket {
    close: () => void;
}

export interface OpenChatSocketOptions {
    config: ChatRealtimeConfig;
    conversationId: string;
    /** Where the socket library asks the signature for the channel. */
    authEndpoint: string;
    /** The same headers the widget sends on every call (token, site key…). */
    headers: () => Record<string, string>;
    onChange: () => void;
    onStatus: (status: ChatSocketStatus) => void;
}

export function openChatSocket(options: OpenChatSocketOptions): ChatSocket {
    let closed = false;
    let pusher: Pusher | null = null;

    const status = (value: ChatSocketStatus) => {
        if (!closed) {
            options.onStatus(value);
        }
    };

    status('connecting');

    import('pusher-js')
        .then(({ default: PusherClient }) => {
            if (closed) {
                return;
            }

            const { config } = options;
            const secure = config.scheme === 'https';

            pusher = new PusherClient(config.key, {
                cluster: 'mt1',
                wsHost: config.host,
                wsPort: config.port,
                wssPort: config.port,
                forceTLS: secure,
                enabledTransports: ['ws', 'wss'],
                disableStats: true,
                channelAuthorization: {
                    endpoint: options.authEndpoint,
                    transport: 'ajax',
                    headersProvider: options.headers,
                },
            });

            pusher.connection.bind(
                'state_change',
                ({ current }: { current: string }) => {
                    if (current === 'connected') {
                        status('live');
                    } else if (
                        ['unavailable', 'failed', 'disconnected'].includes(
                            current,
                        )
                    ) {
                        status('fallback');
                    } else {
                        status('connecting');
                    }
                },
            );

            const channel = pusher.subscribe(
                `private-support-chat.${options.conversationId}`,
            );

            channel.bind('chat.changed', () => {
                if (!closed) {
                    options.onChange();
                }
            });
            // A refused signature (token no longer valid, socket off) is not
            // fatal: the chat keeps polling.
            channel.bind('pusher:subscription_error', () =>
                status('fallback'),
            );
        })
        .catch(() => status('fallback'));

    return {
        close() {
            closed = true;
            pusher?.disconnect();
            pusher = null;
        },
    };
}
