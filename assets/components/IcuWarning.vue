<template>
  <!-- A problem of the placeholders (e.g. a placeholder missing its "}"): the site would show the text as it is. Like the
       warnings of Craft's fields -->
  <p class="warning has-icon icu-warning">
    <span class="icon" aria-hidden="true"></span>
    <span><slot></slot></span>
  </p>
</template>

<style scoped>
.icu-warning {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.4;
}
</style>
