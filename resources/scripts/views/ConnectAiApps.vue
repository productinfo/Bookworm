<template>
    <div class="connect" v-if="url">
        <h2>Connect AI Apps</h2>
        <p class="intro">An AI app can read and change your books and notes over MCP. Pick your app. It signs in through your browser as you.</p>

        <div class="tabs" role="tablist">
            <div
                v-for="client in clients"
                :key="client.id"
                role="tab"
                tabindex="0"
                :aria-selected="client.id === selectedId"
                :class="{ 'tab-active': client.id === selectedId }"
                @click="selectedId = client.id"
                @keydown.enter="selectedId = client.id"
                @keydown.space.prevent="selectedId = client.id"
            >{{ client.label }}</div>
        </div>

        <ol class="steps">
            <li v-for="(step, index) in selected.steps" :key="selected.id + index">
                <!-- Written in this file, never from outside. -->
                <span v-html="step.text"></span>
                <CopyBlock v-if="step.code" :text="step.code" />
            </li>
        </ol>
        <details v-if="selected.byHand" :key="selected.id">
            <summary>Or edit ~/.codex/config.toml by hand</summary>
            <p>The Codex IDE extension and desktop app read the same file. Add this, then sign in with <code>codex mcp login bookworm</code>.</p>
            <CopyBlock :text="selected.byHand" />
        </details>

        <section>
            <h3>Connected apps</h3>
            <p v-if="!apps.length" class="muted">No apps connected yet. An app appears here after it signs in.</p>
            <ul v-else>
                <li v-for="app in apps" :key="app.id">
                    <div>
                        <div class="app-name">{{ app.name }}</div>
                        <div class="muted">
                            Read and write · since {{ formatDate(app.connected_at) }} ·
                            {{ app.last_used_at ? `last used ${formatDateTime(app.last_used_at)}` : 'not used yet' }}
                        </div>
                    </div>
                    <button type="button" class="secondary" @click="disconnect(app)">Disconnect</button>
                </li>
            </ul>
        </section>
    </div>
    <div v-else-if="failed">
        <p class="mb-1em">Could not load your connected apps.</p>
        <button type="button" @click="load()">Try again</button>
    </div>
</template>

<script>
import dayjs from 'dayjs'
import CopyBlock from '@/scripts/components/CopyBlock.vue'
import { askQuietly } from '@/scripts/utils/outsideChanges.js'
import { gotNoAnswer } from '@/scripts/utils/unansweredSaves.js'

const NAME = 'bookworm'

export default {
    components: {
        CopyBlock
    },
    data() {
        return {
            url: null,
            apps: [],
            failed: false,
            selectedId: 'claude-code'
        }
    },
    computed: {
        clients() {
            const url = this.url

            // Terminal tools, then web apps, then the desktop app.
            return [
                {
                    id: 'claude-code',
                    label: 'Claude Code',
                    steps: [
                        { text: 'In a terminal:', code: `claude mcp add --scope user --transport http ${NAME} ${url}` },
                        { text: `In Claude Code run <code>/mcp</code>, pick <b>${NAME}</b> and choose <b>Authenticate</b>. A browser opens. Sign in and allow it.` }
                    ]
                },
                {
                    id: 'codex',
                    label: 'Codex',
                    steps: [
                        { text: 'In a terminal:', code: `codex mcp add ${NAME} --url ${url}\ncodex mcp login ${NAME}` },
                        { text: 'Sign in and allow it in the browser Codex opens. The tools load on the next run.' }
                    ],
                    byHand: `[mcp_servers.${NAME}]\nurl = "${url}"\nauth = "oauth"`
                },
                {
                    id: 'claude-web',
                    label: 'Claude (web)',
                    steps: [
                        { text: 'On claude.ai open <b>Settings</b>, then <b>Connectors</b>, then <b>Add custom connector</b>. On a Team or Enterprise plan an owner does this once.' },
                        { text: 'Paste this URL and click <b>Add</b>:', code: url },
                        { text: 'Click <b>Connect</b>, sign in and allow it. The tools then appear in the chat\'s tool menu.' }
                    ]
                },
                {
                    id: 'chatgpt',
                    label: 'ChatGPT (web)',
                    steps: [
                        { text: 'Turn on <b>Developer mode</b> in ChatGPT\'s settings. A managed workspace needs an admin to allow custom connectors.' },
                        { text: 'In <b>Settings</b> open <b>Connectors</b> and choose <b>Create</b>.' },
                        { text: `Name it <code>${NAME}</code>, set authentication to <b>OAuth</b>, and use this URL:`, code: url },
                        { text: `Create it, sign in and allow it. In a chat, switch <b>${NAME}</b> on from the tools menu.` }
                    ]
                },
                {
                    id: 'claude-desktop',
                    label: 'Claude Desktop',
                    steps: [
                        { text: 'Open <b>Settings</b>, then <b>Connectors</b>, then <b>Add custom connector</b>.' },
                        { text: `Name it <code>${NAME}</code>, paste this URL and click <b>Add</b>:`, code: url },
                        { text: 'Click <b>Connect</b>, sign in and allow it. Leave the advanced OAuth fields blank.' }
                    ]
                }
            ]
        },
        selected() {
            return this.clients.find(client => client.id === this.selectedId)
        }
    },
    created() {
        this.load()
        window.addEventListener('focus', this.loadQuietly)
    },
    beforeUnmount() {
        window.removeEventListener('focus', this.loadQuietly)
    },
    methods: {
        // On coming back to this tab, since connecting happens in another one.
        loadQuietly() {
            return this.load(askQuietly)
        },
        load(ask = axios.get) {
            return ask('/json/connected-apps').then(({ data }) => {
                this.url = data.url
                this.apps = data.apps
                this.failed = false
            }).catch(() => {
                this.failed = true
            })
        },
        disconnect(app) {
            if (!confirm(`Disconnect "${app.name}"?\n\nIt can no longer read or change your books and notes until you connect it again. Your books and notes are not affected.`)) {
                return
            }

            axios.delete(`/json/connected-apps/${app.id}`).then(() => {
                this.$snotify.success(`${app.name} disconnected`)
                return this.load()
            }).catch(response => {
                this.$snotify.error(gotNoAnswer(response) ? `Bookworm did not answer, so ${app.name} may still be connected. Reload this page to check.` : `Could not disconnect ${app.name}. It is still connected.`)
            })
        },
        formatDate(date) {
            return dayjs(date).format('DD-MMM-YYYY')
        },
        formatDateTime(date) {
            return dayjs(date).format('DD-MMM-YYYY h:mm A')
        }
    }
}
</script>

<style scoped>
.connect {
    max-width: 44em;
    line-height: 1.5;
}

h2 {
    font-size: 1.25em;
}

.intro {
    margin: 0.5em 0 1em;
}

.tabs {
    flex-wrap: wrap;
    max-width: 100%;
    overflow: visible;
}

.steps {
    margin: 1em 0 0;
    padding-left: 1.4em;
}

.steps > li {
    list-style: decimal;
    margin-bottom: 0.75em;
}

.steps :deep(code),
details code {
    padding: 0 0.3em;
    border-radius: 3px;
    background: #f0f0f0;
}

details {
    margin-left: 1.4em;
}

summary {
    cursor: pointer;
}

details p {
    margin-top: 0.5em;
}

section {
    margin-top: 1.5em;
    padding-top: 1.25em;
    border-top: 1px solid var(--color-border);
}

h3 {
    font-size: 1em;
    margin-bottom: 0.5em;
}

ul {
    margin: 0;
    padding: 0;
    list-style: none;
}

ul > li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1em;
    padding: 0.5em 0;
}

ul > li button {
    flex-shrink: 0;
}

.app-name {
    font-weight: 600;
}

.muted {
    color: var(--color-text-muted);
    font-size: var(--font-size-base);
}
</style>
