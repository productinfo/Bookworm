<template>
    <div class="recycle-bin" v-if="entries">
        <div class="header">
            <h2>Recycle Bin</h2>
            <form v-if="confirmingEmpty" class="empty-confirm" @submit.prevent="empty" @keydown.esc="confirmingEmpty = false">
                <label for="empty-confirm">Type <b>yes</b> to delete everything here for good:</label>
                <input id="empty-confirm" type="text" v-model="emptyConfirmText" autocomplete="off" autocapitalize="none" v-focus>
                <button :disabled="emptyConfirmText.trim().toLowerCase() !== 'yes'">Empty Recycle Bin</button>
                <button type="button" class="secondary" @click="confirmingEmpty = false">Cancel</button>
            </form>
            <button v-else-if="entries.length" type="button" class="secondary" @click="startEmpty">Empty Recycle Bin</button>
        </div>

        <p class="muted">Books you or an AI app remove from your list are kept here with their notes until you delete them.</p>

        <p v-if="!entries.length">The Recycle Bin is empty.</p>
        <ul v-else>
            <li v-for="entry in entries" :key="entry.id">
                <div>
                    <div class="entry-name">{{ entry.book }}</div>
                    <div class="muted">
                        {{ entry.author }} · {{ statuses[entry.status] }} · {{ entry.has_notes ? 'with notes' : 'no notes' }} · removed {{ formatDateTime(entry.deleted_at) }}
                    </div>
                </div>
                <div class="actions">
                    <button type="button" :disabled="changing" @click="restore(entry)">Restore</button>
                    <button type="button" class="secondary" :disabled="changing" @click="deletePermanently(entry)">Delete permanently</button>
                </div>
            </li>
        </ul>
    </div>
    <div v-else-if="failed">
        <p class="mb-1em">Could not load the Recycle Bin.</p>
        <button type="button" @click="load">Try again</button>
    </div>
</template>

<script>
import dayjs from 'dayjs'
import { askQuietly, watchForOutsideChanges } from '@/scripts/utils/outsideChanges.js'
import { gotNoAnswer } from '@/scripts/utils/unansweredSaves.js'

export default {
    data() {
        return {
            entries: null,
            failed: false,
            // True until the list shows the change, so a second click does not repeat it.
            changing: false,
            confirmingEmpty: false,
            emptyConfirmText: '',
            statuses: {
                TO_READ: 'To Read',
                CURRENTLY_READING: 'Currently Reading',
                READ: 'Read',
                ABANDONED: 'Abandoned'
            }
        }
    },
    created() {
        this.load()
        this.stopWatching = watchForOutsideChanges(this.loadOutsideChange, this.show)
    },
    beforeUnmount() {
        this.stopWatching()
    },
    methods: {
        load() {
            return axios.get('/json/recycle-bin').then(({ data }) => {
                this.show(data)
            }).catch(() => {
                this.failed = true
            })
        },
        show(entries) {
            this.entries = entries
            this.failed = false
            if (!entries.length) {
                this.confirmingEmpty = false
            }
        },
        async loadOutsideChange() {
            const shown = this.entries
            if (!shown) {
                return
            }

            const { data } = await askQuietly('/json/recycle-bin')

            // Something restored or deleted here meanwhile makes this answer old.
            if (this.entries === shown && JSON.stringify(data) !== JSON.stringify(shown)) {
                return data
            }
        },
        startEmpty() {
            this.emptyConfirmText = ''
            this.confirmingEmpty = true
        },
        restore(entry) {
            this.change(axios.post(`/json/recycle-bin/${entry.id}/restore`), `${entry.book} is back on your list`, `Could not restore ${entry.book}`)
        },
        deletePermanently(entry) {
            if (!confirm(`Delete "${entry.book}" from the Recycle Bin for good?\n\nIts status, dates, rating and notes cannot be brought back. The book itself stays in Bookworm.`)) {
                return
            }

            this.change(axios.delete(`/json/recycle-bin/${entry.id}`), `${entry.book} deleted permanently`, `Could not delete ${entry.book}`)
        },
        empty() {
            this.confirmingEmpty = false
            this.change(axios.delete('/json/recycle-bin', { data: { ids: this.entries.map(entry => entry.id) } }), 'Recycle Bin emptied', 'Could not empty the Recycle Bin')
        },
        change(request, done, failed) {
            this.changing = true
            request.then(() => {
                this.$snotify.success(done)
            }).catch(response => {
                if (gotNoAnswer(response)) {
                    this.$snotify.error('Bookworm did not answer. The list here shows whether it worked once you are back online.')
                    return
                }
                this.$snotify.error(response.status === 409 ? response.data : failed)
            }).then(this.load).then(() => {
                this.changing = false
            })
        },
        formatDateTime(date) {
            return dayjs(date).format('DD-MMM-YYYY h:mm A')
        }
    }
}
</script>

<style scoped>
.recycle-bin {
    max-width: 50em;
    line-height: 1.5;
}

.header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5em 1em;
    margin-bottom: 0.5em;
}

h2 {
    font-size: 1.25em;
}

.empty-confirm {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5em;
    font-size: var(--font-size-base);
}

.empty-confirm input {
    width: 4em;
    padding: 5px 8px;
    border: 1px solid var(--color-border);
    border-radius: 4px;
    font: inherit;
}

ul {
    margin: 1em 0 0;
    padding: 0;
    list-style: none;
}

li {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5em 1em;
    padding: 0.75em 0;
    border-top: 1px solid var(--color-border);
}

li > div:first-child {
    flex: 1 1 18em;
    min-width: 0;
}

.actions {
    display: flex;
    gap: 0.5em;
}

.entry-name {
    font-weight: 600;
}

.muted {
    color: var(--color-text-muted);
    font-size: var(--font-size-base);
}
</style>
