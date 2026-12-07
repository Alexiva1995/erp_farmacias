<script setup>
import GenerateInventoryBookPeriodDialog from "@/components/fiscal/GenerateInventoryBookPeriodDialog.vue";
import ImportInventoryBaseDialog from "@/components/fiscal/ImportInventoryBaseDialog.vue";
import InventoryBookTable from "@/components/fiscal/InventoryBookTable.vue";
import PurchaseBookFilters from "@/components/fiscal/PurchaseBookFilters.vue";
import axios from "@/plugins/axios";
import { Swal, toast } from "@/plugins/sweetalert";
import { onMounted, reactive, ref } from "vue";
import { useRouter } from "vue-router";

const router = useRouter();

const loading = ref(false);
const books = ref([]);
const totalBooks = ref(0);
const page = ref(1);
const itemsPerPage = ref(15);

const filters = reactive({
  year: new Date().getFullYear(),
  month: null,
  status: null,
});

const showGenerateModal = ref(false);
const isGenerating = ref(false);
const showImportBaseModal = ref(false);
const isImportingBase = ref(false);
const isRecalculatingCascade = ref(false);
const deletingBookId = ref(null);

const fetchBooks = async () => {
  loading.value = true;
  try {
    const response = await axios.get("/inventory-books", {
      params: {
        page: page.value,
        per_page: itemsPerPage.value,
        year: filters.year || undefined,
        month: filters.month || undefined,
        status: filters.status || undefined,
      },
    });

    books.value = response.data?.data || [];
    totalBooks.value = response.data?.pagination?.total || 0;
  } catch (error) {
    console.error("Error al cargar libros de inventario:", error);
    toast.error("Ocurrió un error al cargar los libros de inventario.");
  } finally {
    loading.value = false;
  }
};

const handleTableOptions = (options) => {
  if (options.page !== undefined) page.value = options.page;
  if (options.itemsPerPage !== undefined) itemsPerPage.value = options.itemsPerPage;
  fetchBooks();
};

const handleClearFilters = () => {
  filters.year = new Date().getFullYear();
  filters.month = null;
  filters.status = null;
  page.value = 1;
  fetchBooks();
};

const openBookDetail = (id) => {
  router.push(`/fiscal/libros/inventario/${id}`);
};

const downloadBlob = async (endpoint, defaultFilename) => {
  try {
    const res = await axios.get(endpoint, { responseType: "blob" });
    const blob = new Blob([res.data]);
    const blobUrl = window.URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = blobUrl;
    link.setAttribute("download", defaultFilename);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    window.URL.revokeObjectURL(blobUrl);
    toast.success("Archivo descargado exitosamente.");
  } catch (err) {
    console.error("Error al descargar archivo:", err);
    toast.error("Ocurrió un error al descargar el archivo.");
  }
};

const handleExportExcel = (id) => {
  downloadBlob(`/inventory-books/${id}/export/excel`, `libro_inventario_${id}.xlsx`);
};

const handleExportPdf = (id) => {
  downloadBlob(`/inventory-books/${id}/export/pdf`, `libro_inventario_${id}.pdf`);
};

const handleExportActa = (id) => {
  downloadBlob(`/inventory-books/${id}/export/acta-desincorporacion`, `acta_desincorporacion_${id}.pdf`);
};

const handleGeneratePeriod = async (formData) => {
  isGenerating.value = true;
  try {
    const res = await axios.post("/inventory-books/generate-period", formData);
    toast.success("Período de inventario generado exitosamente.");
    showGenerateModal.value = false;
    await fetchBooks();
    if (res.data?.data?.id) {
      openBookDetail(res.data.data.id);
    }
  } catch (err) {
    console.error("Error al generar período de inventario:", err);
    toast.error(err.response?.data?.message || "No se pudo generar el período de inventario.");
  } finally {
    isGenerating.value = false;
  }
};

const handleDeleteBook = async (book) => {
  const result = await Swal.fire({
    title: "¿Eliminar período?",
    html: `
      <p class="mb-2">Se eliminará el período <strong>${book.period_label}</strong> del Libro de Inventario.</p>
      <p class="text-caption text-medium-emphasis mb-0">Solo se borrará el registro del libro fiscal; el stock actual de productos, facturas y ventas no se modifican.</p>
    `,
    icon: "warning",
    showCancelButton: true,
    confirmButtonText: "Sí, eliminar",
    cancelButtonText: "Cancelar",
    confirmButtonColor: "#d33",
  });

  if (!result.isConfirmed) return;

  deletingBookId.value = book.id;
  try {
    const res = await axios.delete(`/inventory-books/${book.id}`);
    toast.success(res.data?.message || "Período eliminado exitosamente.");
    await fetchBooks();
  } catch (error) {
    console.error("Error al eliminar período del libro de inventario:", error);
    toast.error(error.response?.data?.message || "No se pudo eliminar el período.");
  } finally {
    deletingBookId.value = null;
  }
};

const handleImportBase = async ({ year, month, file }) => {
  isImportingBase.value = true;
  try {
    const formData = new FormData();
    formData.append("year", String(year));
    formData.append("month", String(month));
    formData.append("file", file);

    const res = await axios.post("/inventory-books/import-base", formData, {
      headers: { "Content-Type": "multipart/form-data" },
    });

    showImportBaseModal.value = false;
    await fetchBooks();

    const matched = res.data?.matched_count ?? 0;
    const unmatched = res.data?.unmatched_count ?? 0;

    if (unmatched > 0) {
      const samples = (res.data?.unmatched_samples || [])
        .slice(0, 8)
        .map((u) => `<li><code>${u.code}</code> - ${u.description || "Sin descripción"}</li>`)
        .join("");

      await Swal.fire({
        title: "Libro base importado",
        html: `
          <p class="mb-2">Se emparejaron <strong>${matched}</strong> productos correctamente.</p>
          <p class="mb-2 text-warning"><strong>${unmatched}</strong> códigos del archivo no existen en el catálogo de productos:</p>
          <ul class="text-left text-caption" style="max-height: 180px; overflow-y: auto;">${samples}</ul>
        `,
        icon: "warning",
        confirmButtonText: "Entendido",
      });
    } else {
      toast.success(res.data?.message || "Libro base importado exitosamente.");
    }
  } catch (err) {
    console.error("Error al importar libro base:", err);
    toast.error(err.response?.data?.message || "No se pudo importar el archivo del libro base.");
  } finally {
    isImportingBase.value = false;
  }
};

const handleRecalculateCascade = async () => {
  const result = await Swal.fire({
    title: "¿Recalcular libros en cascada?",
    text: "Se generarán los períodos faltantes desde el libro base hasta el mes actual y se sincronizarán en orden cronológico para heredar los saldos iniciales.",
    icon: "question",
    showCancelButton: true,
    confirmButtonText: "Sí, recalcular",
    cancelButtonText: "Cancelar",
  });

  if (!result.isConfirmed) return;

  isRecalculatingCascade.value = true;
  try {
    const res = await axios.post("/inventory-books/recalculate-cascade");
    toast.success(res.data?.message || "Recálculo en cascada completado.");
    await fetchBooks();
  } catch (err) {
    console.error("Error al recalcular en cascada:", err);
    toast.error(err.response?.data?.message || "Error al recalcular en cascada.");
  } finally {
    isRecalculatingCascade.value = false;
  }
};

onMounted(() => {
  fetchBooks();
});
</script>

<template>
  <div class="inventory-books-page">
    <VCard class="mb-4 pa-4 rounded-lg">
      <div class="d-flex align-center justify-space-between flex-wrap gap-3">
        <div class="d-flex align-center gap-3">
          <VAvatar color="primary" variant="tonal" rounded size="44">
            <VIcon icon="tabler-clipboard-list" size="26" />
          </VAvatar>
          <div>
            <h1 class="text-h5 font-weight-bold mb-0">Libro de Inventario (Art. 177 LISR)</h1>
            <p class="text-caption text-medium-emphasis mb-0">
              Registro detallado de entrada y salida de mercancías, valoración al último costo en Bs del período, y control de desincorporaciones ante el SENIAT.
            </p>
          </div>
        </div>

        <div class="d-flex align-center gap-2 flex-wrap">
          <VBtn
            color="primary"
            variant="outlined"
            prepend-icon="tabler-file-upload"
            @click="showImportBaseModal = true"
          >
            Importar Base
          </VBtn>
          <VBtn
            color="info"
            variant="outlined"
            prepend-icon="tabler-refresh-dot"
            :loading="isRecalculatingCascade"
            :disabled="isRecalculatingCascade"
            @click="handleRecalculateCascade"
          >
            Recalcular Cascada
          </VBtn>
          <VBtn
            color="primary"
            prepend-icon="tabler-calendar-plus"
            @click="showGenerateModal = true"
          >
            Nuevo Período
          </VBtn>
          <VBtn
            icon
            variant="outlined"
            color="secondary"
            :loading="loading"
            @click="fetchBooks"
          >
            <VIcon icon="tabler-refresh" />
          </VBtn>
        </div>
      </div>
    </VCard>

    <PurchaseBookFilters
      v-model:year="filters.year"
      v-model:month="filters.month"
      v-model:status="filters.status"
      :loading="loading"
      @clear="handleClearFilters"
      @create-period="showGenerateModal = true"
      @refresh="fetchBooks"
    />

    <InventoryBookTable
      :books="books"
      :loading="loading"
      :deleting-id="deletingBookId"
      :total-items="totalBooks"
      :page="page"
      :items-per-page="itemsPerPage"
      @update:options="handleTableOptions"
      @view-detail="openBookDetail"
      @export-excel="handleExportExcel"
      @export-pdf="handleExportPdf"
      @export-acta="handleExportActa"
      @delete-book="handleDeleteBook"
    />

    <GenerateInventoryBookPeriodDialog
      v-model="showGenerateModal"
      :is-generating="isGenerating"
      @submit="handleGeneratePeriod"
    />

    <ImportInventoryBaseDialog
      v-model="showImportBaseModal"
      :is-importing="isImportingBase"
      @submit="handleImportBase"
    />
  </div>
</template>

<style scoped>
.inventory-books-page {
  width: 100%;
}
</style>
