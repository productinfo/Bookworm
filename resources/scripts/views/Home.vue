<template>
    <div>
        <div class="d-f flex-jc-sb flex-ai-c mb-1em home-toolbar">
            <div>
                <Tabs
                    :tabs="tabs"
                    v-model="activeTab"
                    value-key="filter"
                    label-key="name"
                />
                <Tabs
                    :tabs="bookTypeFilters"
                    v-model="activeBookTypeFilter"
                    value-key="filter"
                    label-key="name"
                    class="ml-1em"
                />
            </div>
            <div class="d-f flex-ai-c" style="gap: 0.5em;">
                <button @click="showAddBookModal = true">+ Add Book</button>
                <button class="secondary" @click="$router.push('/recycle-bin')">Recycle Bin</button>
                <Tabs
                    :tabs="viewModeOptions"
                    v-model="viewMode"
                />
            </div>
        </div>
        <div>
            <DataTable v-if="viewMode === 'table'" :fields="fields" :field-html="fieldHtml" :route="routeUrl" item-actions-width="15em" :bus="bus">
                <template #item-actions="{ item }">
                    <button @click="viewBook(item.book_id)">View</button>
                    <button class="ml-0_5em" @click="startEdit(item)">Edit</button>
                    <button class="ml-0_5em" @click="deleteItem(item)">Delete</button>
                </template>
            </DataTable>
            <GridView v-else :route="routeUrl" :bus="bus">
                <template #item-actions="{ item }">
                    <button @click="viewBook(item.book_id)">View</button>
                    <button class="ml-0_5em" @click="startEdit(item)">Edit</button>
                    <button class="ml-0_5em" @click="deleteItem(item)">Delete</button>
                </template>
            </GridView>
        </div>
        <Modal v-model:showModal="showModal">
            <template #title>{{ book.book }} by {{ book.author }}</template>
            <ChangedElsewhere v-if="changedElsewhere" @load="loadLatest" />
            <form @submit.prevent="updateBook">
                <div class="form-group">
                    <label>Status</label>
                    <select v-model="book.status" required>
                        <option value="TO_READ">To Read</option>
                        <option value="CURRENTLY_READING">Currently Reading</option>
                        <option value="READ">Read</option>
                        <option value="ABANDONED">Abandoned</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Started Reading</label>
                    <input type="date" v-model="book.started_reading">
                </div>
                <div class="form-group">
                    <label>Completed Reading</label>
                    <input type="date" v-model="book.completed_reading">
                </div>
                <div class="form-group">
                    <label>Rating</label>
                    <select v-model="book.rating">
                        <option v-for="rating in ratings" :value="rating.rating">{{ rating.description }}</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Notes</label>
                    <PlainNotes v-if="book.notes_type !== 2" v-model="book.notes" />
                    <DateMarkedNotes v-else ref="dateMarkedNotes" v-model="book.notes" />
                </div>
                <div class="form-group">
                    <label>Reading Medium</label>
                    <input type="text" v-model="book.reading_medium">
                </div>
                <button>Save</button>
            </form>
        </Modal>
        <AddBookModal v-model="showAddBookModal" @book-added="onBookAdded" />
    </div>
</template>

<script>
import ChangedElsewhere from '@/scripts/components/ChangedElsewhere.vue'
import DataTable from '@/scripts/components/DataTable.vue'
import DateMarkedNotes from '@/scripts/components/DateMarkedNotes.vue'
import GridView from '@/scripts/components/GridView.vue'
import mitt from 'mitt'
import Modal from '@/scripts/components/Modal.vue'
import PlainNotes from '@/scripts/components/PlainNotes.vue'
import Tabs from '@/scripts/components/Tabs.vue'
import AddBookModal from '@/scripts/components/AddBookModal.vue'
import { getBookTypes, ratings } from '@/scripts/sharedData.js'
import { findArrivedSave, gotNoAnswer } from '@/scripts/utils/unansweredSaves.js'

export default {
    components: {
        ChangedElsewhere,
        DataTable,
        DateMarkedNotes,
        GridView,
        Modal,
        PlainNotes,
        Tabs,
        AddBookModal
    },
    data() {
        return {
            tabs: [
                {
                    name: 'Currently Reading + Read',
                    filter: 'CURRENTLY_READING,READ'
                },
                {
                    name: 'Currently Reading',
                    filter: 'CURRENTLY_READING'
                },
                {
                    name: 'Read',
                    filter: 'READ'
                },
                {
                    name: 'To Read',
                    filter: 'TO_READ'
                },
                {
                    name: 'Abandoned',
                    filter: 'ABANDONED'
                }
            ],
            activeTab: 'CURRENTLY_READING,READ',
            bookTypeFilters: [],
            activeBookTypeFilter: 'ALL',
            viewModeOptions: [
                { value: 'table', label: 'Table' },
                { value: 'grid', label: 'Grid' }
            ],
            viewMode: 'table',
            bus: mitt(),
            fieldHtml: ['notes'],
            showModal: false,
            showAddBookModal: false,
            changedElsewhere: false,
            // The copies of this book sent from the dialog that got no answer, which may or may not have arrived.
            unanswered: [],
            book: {},
            ratings
        }
    },
    computed: {
        routeUrl() {
            let url = `/json/user/books?status=${this.activeTab}`
            if (this.activeBookTypeFilter !== 'ALL') {
                url += `&book_type=${this.activeBookTypeFilter}`
            }
            return url
        },
        fields() {
            let fields = [
                {
                    fieldName: 'Book',
                    field: 'book'
                },
                {
                    fieldName: 'Author',
                    field: 'author'
                },
                {
                    fieldName: 'Type',
                    field: 'book_type'
                }
            ]

            if(this.activeTab === 'READ' || this.activeTab === 'CURRENTLY_READING,READ') {
                fields.push(...[
                    {
                        fieldName: 'Started Reading',
                        field: 'started_reading_display'
                    },
                    {
                        fieldName: 'Completed Reading',
                        field: 'completed_reading_display'
                    },
                    {
                        fieldName: 'Rating',
                        field: 'rating_display'
                    }
                ])
            }

            if(this.activeTab === 'CURRENTLY_READING') {
                fields.push({
                    fieldName: 'Started Reading',
                    field: 'started_reading_display'
                })
            }

            if(this.activeTab === 'CURRENTLY_READING' || this.activeTab === 'READ') {
                fields.push({
                    fieldName: 'Reading Medium',
                    field: 'reading_medium'
                })
            }

            return fields
        }
    },
    watch: {
        activeTab() {
            localStorage.setItem('Bookworm-Home-ActiveTab', this.activeTab)
        },
        activeBookTypeFilter() {
            localStorage.setItem('Bookworm-Home-ActiveBookTypeFilter', this.activeBookTypeFilter)
        },
        viewMode() {
            localStorage.setItem('Bookworm-Home-ViewMode', this.viewMode)
        }
    },
    methods: {
        viewBook(bookId) {
            this.$router.push({ path: `/book/${bookId}` })
        },
        startEdit(item) {
            // Opened again, the same book may still have a save that got no answer.
            if (item.id !== this.book.id) {
                this.unanswered = []
            }
            this.book = JSON.parse(JSON.stringify(item))
            if (this.book.notes_type === 2) {
                try {
                    this.book.notes = JSON.parse(this.book.notes || '[]')
                } catch {
                    this.book.notes = []
                }
            }
            this.changedElsewhere = false
            this.showModal = true
        },
        updateBook() {
            let loader = this.$loading.show()
            const book = JSON.parse(JSON.stringify(this.book))
            axios.put(`/json/user/books/${this.book.id}`, book, { keepPage: true }).then(() => {
                this.unanswered = []
                this.bus.emit('refreshDataTable')
                this.showModal = false
                loader.hide()
                this.$snotify.success('Book Updated')
            }).catch(async response => {
                loader.hide()
                if (response.status === 409) {
                    let arrived
                    try {
                        arrived = await findArrivedSave(this.book.book_id, this.unanswered)
                    } catch {
                        this.tellNoAnswer()
                        return
                    }
                    if (arrived) {
                        this.book.revision = arrived.revision
                        this.unanswered = []
                        this.updateBook()
                        return
                    }
                    this.changedElsewhere = true
                    return
                }
                if (response.status === 401) {
                    this.$snotify.error('Not saved, because you are signed out. Sign in again in another tab, then press Save here.')
                    return
                }
                if (gotNoAnswer(response)) {
                    this.unanswered.push(book)
                    this.tellNoAnswer()
                    return
                }
                this.$snotify.error(response.status === 404 ? 'This book is no longer on your list' : response.data)
            })
        },
        tellNoAnswer() {
            this.$snotify.error('This may not be saved, because Bookworm did not answer. Press Save again once you are back online.')
        },
        loadLatest() {
            // Nothing can be typed or opened meanwhile, which the answer would replace.
            let loader = this.$loading.show()
            axios.get(`/json/books/${this.book.book_id}`).then(({ data }) => {
                const { status, started_reading, completed_reading, rating, notes, notes_type, reading_medium, revision } = data
                // A note left open holds text from the old copy, and saving it would undo the new one.
                this.$refs.dateMarkedNotes?.cancelEdit()
                Object.assign(this.book, { status, started_reading, completed_reading, rating, notes, notes_type, reading_medium, revision })
                this.changedElsewhere = false
            }).catch(() => {
                this.$snotify.error('Could not load the latest version')
            }).then(() => loader.hide())
        },
        deleteItem(item) {
            if(!confirm(`Move "${item.book}" to the Recycle Bin?\n\nYou can restore it from there, with its notes.`)) {
                return
            }
            let loader = this.$loading.show()
            axios.delete(`/json/user/books/${item.id}`).then(() => {
                this.bus.emit('refreshDataTable')
                this.showModal = false
                loader.hide()
                this.$snotify.success('Moved to the Recycle Bin')
            }).catch(response => {
                loader.hide()
                this.$snotify.error(response.data)
            })
        },
        onBookAdded(status) {
            const match = this.tabs.find(t => t.filter === status)
            if (match) this.activeTab = match.filter
            this.bus.emit('refreshDataTable')
        },
        async fetchBookTypes() {
            try {
                const bookTypes = await getBookTypes()
                this.bookTypeFilters = [
                    { name: 'All', filter: 'ALL' },
                    ...bookTypes.map(bookType => ({
                        name: bookType.name,
                        filter: bookType.id.toString()
                    }))
                ]
            } catch (error) {
                console.error('Failed to fetch book types:', error)
                this.bookTypeFilters = [{ name: 'All', filter: 'ALL' }]
            }
        }
    },
    created() {
        let activeTab = localStorage.getItem('Bookworm-Home-ActiveTab')
        let activeBookTypeFilter = localStorage.getItem('Bookworm-Home-ActiveBookTypeFilter')
        let viewMode = localStorage.getItem('Bookworm-Home-ViewMode')

        if(activeTab) {
            this.activeTab = activeTab
        }
        if(activeBookTypeFilter) {
            this.activeBookTypeFilter = activeBookTypeFilter
        }
        if(viewMode) {
            this.viewMode = viewMode
        } else if (window.innerWidth <= 768) {
            this.viewMode = 'grid'
        }

        this.fetchBookTypes()
    }
}
</script>

<style scoped>
@media (max-width: 768px) {
    .home-toolbar {
        flex-wrap: wrap;
        gap: 0.5em;
    }

    /* Filter row (status + book type selects) */
    .home-toolbar > div:first-child {
        display: flex;
        width: 100%;
        gap: 0.5em;
    }

    /* Make each select fill half the row */
    .home-toolbar > div:first-child :deep(.tab-select) {
        flex: 1;
        min-width: 0;
        margin-left: 0;
    }

    /* Actions row (Add Book button + view-mode select) — already flex from template */
    .home-toolbar > div:last-child {
        width: 100%;
    }

    /* Add Book button fills remaining space, view-mode select stays natural width */
    .home-toolbar > div:last-child > button {
        flex: 1;
    }
}
</style>
