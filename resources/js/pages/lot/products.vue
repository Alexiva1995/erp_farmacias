<script setup>
import { onMounted } from "vue";
import { useRouter } from "vue-router";

const router = useRouter();

onMounted(() => {
  // Redirigir a la vista principal de lotes
  router.replace({ name: "lot-list" });
});
</script>

<template>
  <div class="d-flex justify-center align-center pa-8">
    <VProgressCircular indeterminate color="primary" />
  </div>
</template>
