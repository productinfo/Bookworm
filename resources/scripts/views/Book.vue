<template>
    <div class="book-form-container" v-if="loaded">
        <ChangedElsewhere v-if="changedElsewhere" @load="fetchBook" />
        <div class="book-header">
            <h1 class="book-title">{{ book.book }}</h1>
            <p class="book-author">by {{ book.author }}</p>
        </div>

        <form class="book-form">
            <div class="form-content">
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Status</label>
                        <select v-model="book.status" class="form-select" required>
                            <option value="TO_READ">To Read</option>
                            <option value="CURRENTLY_READING">Currently Reading</option>
                            <option value="READ">Read</option>
                            <option value="ABANDONED">Abandoned</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Rating</label>
                        <select v-model="book.rating" class="form-select">
                            <option :value="null">No rating</option>
                            <option v-for="rating in ratings" :value="rating.rating">{{ rating.description }}</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Started Reading</label>
                        <input type="date" v-model="book.started_reading" class="form-input">
                    </div>

                    <div class="form-group">
                        <label class="form-label">Completed Reading</label>
                        <input type="date" v-model="book.completed_reading" class="form-input">
                    </div>

                    <div class="form-group">
                        <label class="form-label">Reading Medium</label>
                        <input type="text" v-model="book.reading_medium" class="form-input" placeholder="e.g., Hardcover, Kindle, Audiobook">
                    </div>

                    <div class="form-group">
                        <label class="form-label">Notes Type</label>
                        <select :value="book.notes_type" @change="handleNotesTypeChange" class="form-select">
                            <option :value="1">Plain Text</option>
                            <option :value="2">Date Marked</option>
                        </select>
                    </div>
                </div>

                <div class="notes-section">
                    <div class="form-group">
                        <label class="form-label">Notes</label>
                        <PlainNotes v-if="book.notes_type === 1" v-model="book.notes" />
                        <DateMarkedNotes v-if="book.notes_type === 2" ref="dateMarkedNotes" v-model="book.notes" />
                    </div>
                </div>
            </div>
        </form>
    </div>
</template>

<script>
import ChangedElsewhere from '@/scripts/components/ChangedElsewhere.vue'
import DateMarkedNotes from '@/scripts/components/DateMarkedNotes.vue'
import PlainNotes from '@/scripts/components/PlainNotes.vue'
import { ratings } from '@/scripts/sharedData.js'
import { setDocumentTitle } from '@/scripts/utils/title.js'
import { askQuietly, checkOpenPages, watchForOutsideChanges } from '@/scripts/utils/outsideChanges.js'
import { findArrivedSave, gotNoAnswer } from '@/scripts/utils/unansweredSaves.js'

export default {
    components: {
        ChangedElsewhere,
        DateMarkedNotes,
        PlainNotes
    },
    props: {
        bookId: Number
    },
    data() {
        return {
            loaded: false,
            book: {},
            // The book as last saved, as JSON.
            originalBook: null,
            // The server's last answer for this book, as JSON, and the revision in it.
            serverCopy: null,
            revision: null,
            saving: false,
            // The copies sent since the last answered save, which may or may not have arrived.
            unanswered: [],
            changedElsewhere: false,
            ratings
        }
    },
    methods: {
        fetchBook() {
            let loader = this.$loading.show()
            axios.get(`/json/books/${this.bookId}`).then(response => {
                this.showBook(response.data)
                loader.hide()
                this.autoScrollPageToBottom()
            }).catch(() => {
                loader.hide()
                this.$snotify.error('Could not load the book')
            })
        },
        showBook(data) {
            const { revision, ...book } = data
            // Null when the book is not on the list, where the other fields start empty.
            book.notes_type ??= 1
            clearTimeout(this.autosaveTimer)
            // A note left open holds text from the old copy, and saving it would undo the new one.
            this.$refs.dateMarkedNotes?.cancelEdit()
            this.showingServerCopy = true
            this.book = book
            this.originalBook = JSON.stringify(book)
            this.serverCopy = JSON.stringify(data)
            this.revision = revision
            this.unanswered = []
            this.changedElsewhere = false
            this.loaded = true
            if (book.book) {
                setDocumentTitle(book.book)
            }
        },
        hasUnsavedEdits() {
            const noteOpen = this.$refs.dateMarkedNotes && this.$refs.dateMarkedNotes.editingNoteIndex !== null
            return noteOpen || this.saving || this.unanswered.length > 0 || JSON.stringify(this.book) !== this.originalBook
        },
        async loadOutsideChange() {
            if (!this.loaded || this.changedElsewhere || this.hasUnsavedEdits()) {
                return
            }

            const known = this.serverCopy
            const { data } = await askQuietly(`/json/books/${this.bookId}`)

            // A save or an edit made here meanwhile makes this answer old.
            if (this.serverCopy === known && !this.hasUnsavedEdits() && JSON.stringify(data) !== known) {
                return data
            }
        },
        autosaveBook() {
            if (this.changedElsewhere) {
                return
            }

            // Only a book on the list can be saved, and its status puts it there.
            if (!this.book.status) {
                this.$snotify.info('Choose a status to put this book on your list. Until then nothing here is saved.')
                return
            }

            // One save at a time, since each one needs the revision the last one made.
            if (this.saving) {
                this.saveAgain = true
                return
            }

            const book = JSON.stringify(this.book)

            // An edit undone after its save got no answer may be on the server, and has to be undone there too.
            if (book === this.originalBook && !this.unanswered.length) {
                this.$snotify.info('Nothing to save')
                return
            }

            this.saving = true
            axios.post(`/json/books/${this.book.id}`, { ...this.book, revision: this.revision }, { keepPage: true }).then(({ data }) => {
                this.$snotify.success('Book Autosaved')
                this.originalBook = book
                this.unanswered = []
                // A title or author changed elsewhere is not on the page yet, so the next check has to show it.
                this.serverCopy = data.book === this.book.book && data.author === this.book.author ? JSON.stringify(data) : ''
                this.revision = data.revision
                // The list or the book's own page can be open behind this one, or have replaced it.
                checkOpenPages()
            }).catch(async response => {
                if (response.status === 401) {
                    this.$snotify.error(this.left
                        ? `Your last change to ${this.book.book} was not saved, because you are signed out`
                        : 'Not saved, because you are signed out. Sign in again in another tab, then change something here to save it.')
                    return
                }
                if (response.status === 409) {
                    let arrived
                    try {
                        arrived = await findArrivedSave(this.book.id, this.unanswered)
                    } catch {
                        this.tellNoAnswer()
                        return
                    }
                    if (arrived) {
                        this.originalBook = JSON.stringify(arrived.copy)
                        this.revision = arrived.revision
                        this.unanswered = []
                        if (JSON.stringify(this.book) === this.originalBook) {
                            this.$snotify.success('Book Autosaved')
                        } else {
                            this.saveAgain = true
                        }
                        return
                    }
                    this.changedElsewhere = true
                    // The notice has nowhere to show once the page is left.
                    if (this.left) {
                        this.$snotify.error(`${this.book.book} was changed somewhere else, so your last change to it was not saved`)
                    }
                    return
                }
                if (gotNoAnswer(response)) {
                    this.unanswered.push(JSON.parse(book))
                    this.tellNoAnswer()
                    return
                }
                this.$snotify.error(response.data)
            }).finally(() => {
                this.saving = false
                if (this.saveAgain) {
                    this.saveAgain = false
                    this.autosaveBook()
                }
            })
        },
        tellNoAnswer() {
            this.$snotify.error(this.left
                ? `Your last change to ${this.book.book} may not be saved, because Bookworm did not answer`
                : 'This may not be saved, because Bookworm did not answer. Once you are back online, change something here to save it.')
        },
        handleNotesTypeChange(event) {
            const newType = parseInt(event.target.value)
            const oldType = this.book.notes_type

            if (this.book.notes && this.book.notes.length > 0) {
                if (!confirm('Changing the notes type will clear existing notes. Are you sure?')) {
                    event.target.value = oldType
                    return
                }

                if (newType === 1) {
                    this.book.notes = ''
                } else if (newType === 2) {
                    this.book.notes = []
                }
            }

            this.book.notes_type = newType
        },
        autoScrollPageToBottom() {
            if (this.book.status === 'CURRENTLY_READING') {
                this.$nextTick(() => {
                    document.documentElement.scrollTo({
                        top: document.documentElement.scrollHeight,
                        behavior: 'smooth'
                    })
                })
            }
        }
    },
    watch: {
        book: {
            handler() {
                if (this.showingServerCopy) {
                    this.showingServerCopy = false
                    return
                }
                clearTimeout(this.autosaveTimer)
                this.autosaveTimer = setTimeout(this.autosaveBook, 500)
            },
            deep: true
        }
    },
    created() {
        this.fetchBook()
        this.stopWatching = watchForOutsideChanges(this.loadOutsideChange, this.showBook)
    },
    beforeUnmount() {
        this.stopWatching()
        this.left = true
    }
}
</script>

<style scoped>
.book-form-container {
    max-width: 1200px;
    margin: 0 auto;
    padding: 2rem;
    background: #ffffff;
    border-radius: 8px;
    box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
}

.book-header {
    margin-bottom: 2rem;
    padding-bottom: 1.5rem;
    border-bottom: 1px solid #e5e7eb;
}

.book-title {
    font-size: 2rem;
    font-weight: 600;
    color: #1f2937;
    margin: 0 0 0.5rem 0;
    line-height: 1.2;
}

.book-author {
    font-size: 1.1rem;
    color: #6b7280;
    margin: 0;
    font-weight: 400;
}

.book-form {
    display: flex;
    flex-direction: column;
    gap: 1.5rem;
}

.form-content {
    display: flex;
    gap: 3rem;
    align-items: flex-start;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 1.5rem;
    flex: 1;
}

.notes-section {
    flex: 3;
}

.form-group {
    display: flex;
    flex-direction: column;
}

.form-label {
    font-weight: 500;
    color: #374151;
    margin-bottom: 0.5rem;
    font-size: 0.9rem;
    text-transform: uppercase;
    letter-spacing: 0.05em;
}

.form-input,
.form-select {
    padding: 0.75rem;
    border: 1px solid #d1d5db;
    border-radius: 4px;
    font-size: 1rem;
    background: #ffffff;
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
}

.form-input:focus,
.form-select:focus {
    outline: none;
    border-color: #3b82f6;
    box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
}

.form-input::placeholder {
    color: #9ca3af;
}

/* Responsive design */
@media (max-width: 1024px) {
    .form-content {
        flex-direction: column;
    }

    .form-grid,
    .notes-section {
        flex: none;
        width: 100%;
    }
}

@media (max-width: 768px) {
    .book-form-container {
        padding: 1rem;
        margin: 0 1rem;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .book-title {
        font-size: 1.5rem;
    }
}
</style>
