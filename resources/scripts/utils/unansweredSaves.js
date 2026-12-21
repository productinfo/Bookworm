import { askQuietly } from '@/scripts/utils/outsideChanges.js'

const FIELDS = ['status', 'started_reading', 'completed_reading', 'rating', 'reading_medium', 'notes_type', 'notes']

// The server trims text and keeps empty text as null, and answers a rating as text.
function comparable(entry) {
    return JSON.stringify(FIELDS.map(field => entry[field]), (key, value) => {
        if (typeof value === 'string') value = value.trim()
        if (value === '' || (Array.isArray(value) && !value.length)) return null
        return Number(key) === FIELDS.indexOf('rating') && value !== null && !isNaN(value) ? Number(value) : value
    })
}

/** Whether a request may have been carried out although no answer to it came back, or only one from the proxy. */
export function gotNoAnswer(response) {
    return !response.status || [502, 503, 504].includes(response.status)
}

/**
 * A save can reach the server while only its answer is lost. The next one is then
 * refused, as if someone else had changed the book. Resolves to the copy sent from
 * here that the server has, with its revision, or to null when it has none of them.
 * Fails when the server cannot be asked.
 */
export async function findArrivedSave(bookId, sentCopies) {
    if (!sentCopies.length) return null

    const { data } = await askQuietly(`/json/books/${bookId}`)
    const copy = sentCopies.find(copy => comparable(copy) === comparable(data))
    return copy ? { copy, revision: data.revision } : null
}
