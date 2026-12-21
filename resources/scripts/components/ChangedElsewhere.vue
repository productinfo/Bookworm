<template>
    <div class="changed-elsewhere" role="alert">
        <div>This book was changed somewhere else after you opened it. Your last change was not saved. Nothing more is saved here until you load the latest version. Copy out anything you want to keep first.</div>
        <button type="button" @click="$emit('load')">Load the latest version</button>
    </div>
</template>

<script>
export default {
    emits: ['load']
}
</script>

<style scoped>
/* Stays in view, since the notes being edited can be far down the page. */
.changed-elsewhere {
    position: sticky;
    top: 0;
    z-index: 2;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.75em 1em;
    margin-bottom: 1em;
    padding: 0.75em 1em;
    border: 1px solid var(--color-primary);
    border-radius: 4px;
    background: #fff8e1;
    line-height: 1.4;
}

.changed-elsewhere > div {
    flex: 1 1 20em;
}
</style>
