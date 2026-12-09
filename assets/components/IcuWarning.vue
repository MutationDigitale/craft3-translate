<template>
  <!-- A problem of an ICU message (e.g. a placeholder missing its "}"): the site would show the text as it is -->
  <p class="icu-warning">
    <craft-icon name="triangle-exclamation" aria-hidden="true"></craft-icon>
    <span><slot></slot></span>
  </p>
</template>

<style scoped>
.icu-warning {
  display: flex;
  gap: var(--c-spacing-xs);
  margin: 0;
  color: var(--c-color-warning-on-quiet, var(--c-text-quiet));
  font-size: 12px;
  line-height: 1.4;
}

.icu-warning craft-icon {
  flex: none;
  margin-block-start: 2px;
}
</style>
