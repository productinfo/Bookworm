<template>
    <div
        class="plain-notes"
        contenteditable="plaintext-only"
        spellcheck="false"
        @input="$emit('update:modelValue', $event.target.innerText)"
        style="outline: none; white-space: pre-wrap; word-break: break-word;"
    ></div>
</template>

<script>
export default {
    props: {
        modelValue: {
            type: String,
            default: ''
        }
    },
    emits: ['update:modelValue'],
    mounted() {
        this.$el.innerText = this.modelValue || ''
    },
    watch: {
        modelValue(val) {
            if (this.$el.innerText !== val) {
                const typed = this.textAroundCaret()
                this.$el.innerText = val || ''
                if (typed) {
                    this.placeCaret(typed, val || '')
                }
            }
        }
    },
    methods: {
        // Notes changed elsewhere can arrive while the caret is here, and replacing the text sends it to the start.
        textAroundCaret() {
            const selection = window.getSelection()
            if (document.activeElement !== this.$el || !this.$el.contains(selection.focusNode)) {
                return null
            }

            const range = document.createRange()
            range.selectNodeContents(this.$el)
            range.setEnd(selection.focusNode, selection.focusOffset)
            const before = this.pieces(range.cloneContents()).map(piece => piece.data ?? '\n').join('')
            const all = this.pieces(this.$el).map(piece => piece.data ?? '\n').join('')
            return { before, after: all.slice(before.length) }
        },
        // The text nodes and line breaks, in order.
        pieces(root) {
            const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT)
            const pieces = []
            while (walker.nextNode()) {
                if (walker.currentNode.data !== undefined || walker.currentNode.nodeName === 'BR') {
                    pieces.push(walker.currentNode)
                }
            }
            return pieces
        },
        placeCaret({ before, after }, text) {
            let left = !text.startsWith(before) && text.endsWith(after) ? text.length - after.length : Math.min(before.length, text.length)
            const selection = window.getSelection()

            for (const piece of this.pieces(this.$el)) {
                const length = piece.data?.length ?? 1
                if (piece.data !== undefined && left <= length) {
                    selection.collapse(piece, left)
                    return
                }
                if (left === 0) {
                    selection.collapse(piece.parentNode, [...piece.parentNode.childNodes].indexOf(piece))
                    return
                }
                left -= length
            }
            selection.selectAllChildren(this.$el)
            selection.collapseToEnd()
        }
    }
}
</script>

<style scoped>
.plain-notes {
    width: 100%;
    padding: 1rem;
    border: 1px solid #d1d5db;
    border-radius: 6px;
    font-size: 1rem;
    background: #ffffff;
    min-height: 250px;
    font-family: inherit;
    line-height: 1.6;
}
</style>
