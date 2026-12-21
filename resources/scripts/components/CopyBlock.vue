<template>
    <div class="copy-block">
        <pre ref="text"><template v-for="part in text.split(/(\s+)/)"><span v-if="part.trim()">{{ part }}</span><template v-else>{{ part }}</template></template></pre>
        <button type="button" class="secondary" @click="copy">{{ copied ? 'Copied' : 'Copy' }}</button>
    </div>
</template>

<script>
export default {
    props: {
        text: {
            type: String,
            required: true
        }
    },
    data() {
        return {
            copied: false
        }
    },
    beforeUnmount() {
        clearTimeout(this.timer)
    },
    methods: {
        async copy() {
            try {
                await navigator.clipboard.writeText(this.text)
            } catch {
                // No clipboard access. The text is selected instead, ready for Ctrl+C.
                window.getSelection().selectAllChildren(this.$refs.text)
                return
            }

            this.copied = true
            clearTimeout(this.timer)
            this.timer = setTimeout(() => { this.copied = false }, 1500)
        }
    }
}
</script>

<style scoped>
.copy-block {
    display: flex;
    align-items: flex-start;
    gap: 0.6em;
    margin-top: 0.4em;
    padding: 0.5em 0.6em;
    border: 1px solid var(--color-border);
    border-radius: 4px;
    background: var(--color-bg-subtle);
}

/* Wraps at spaces and never scrolls sideways. A long address, which has no
   spaces, is the one thing allowed to break inside. */
pre {
    flex: 1;
    min-width: 0;
    margin: 0;
    font-family: Consolas, Menlo, monospace;
    font-size: var(--font-size-base);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

/* Keeps a line from breaking after the dashes of an option such as --scope. */
span {
    display: inline-block;
    max-width: 100%;
}

/* One width for both labels, so the text beside it never moves. */
button {
    flex-shrink: 0;
    min-width: 5.5em;
}
</style>
