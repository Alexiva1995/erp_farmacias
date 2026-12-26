import { computed } from "vue";
import { storeToRefs } from "pinia";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { formatCurrency } from "@/utils/currencyFormatter";
import { formatDateSimple, parseLocalDate } from "@/utils/formatters";

/**
 * Composable de formateo y presentación compartida para vistas de productos
 * (tabla de escritorio y tarjeta móvil).
 */
export function useProductFormatting() {
  const brandingStore = useBrandingStore();

  // Banderas de vertical de negocio y visibilidad operativa desde brandingStore
  const {
    isPharmacy,
    isRestaurant,
    isMiniMarket,
    isSportsRental,
    isSaasAdmin,
  } = storeToRefs(brandingStore);

  const showStock = computed(() => brandingStore.settings?.enable_stock_control !== false);
  const showExpirations = computed(
    () => brandingStore.settings?.enable_expirations !== false && brandingStore.settings?.enable_lots !== false,
  );
  const showLots = computed(() => brandingStore.settings?.enable_lots !== false);
  const showLocations = computed(() => brandingStore.settings?.enable_locations !== false);

  /**
   * Determina el color del indicador de stock según disponibilidad y vertical.
   */
  const getStockColor = (item, customStock = null) => {
    const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
    if (stock <= 0) return "error";

    if (isRestaurant.value) {
      const presentation = Number(item.presentation) || 0;
      const isGramOrMl = item.unit_of_measure === "g" || item.unit_of_measure === "ml";
      if ((presentation > 1 || isGramOrMl) && stock < 1) {
        return "warning";
      }
    }

    return "success";
  };

  /**
   * Formatea el stock principal según las reglas de cada vertical.
   */
  const formatPrimaryStock = (item, customStock = null) => {
    const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
    if (isSportsRental.value || isMiniMarket.value) {
      return Math.round(stock).toString();
    }
    if (!isRestaurant.value) {
      return stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
    }
    const presentation = Number(item.presentation) || 1;
    const unit = item.unit_of_measure || "und";

    if (presentation > 1) {
      const totalUnits = Math.round(stock * presentation);
      return `${totalUnits.toLocaleString("es-CO")} ${unit}`;
    }

    const formatted = stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
    return `${formatted} ${unit}`;
  };

  /**
   * Formatea el desglose secundario de empaques/displays para restaurante.
   */
  const formatSecondaryStock = (item, customStock = null) => {
    if (!isRestaurant.value) return null;
    const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
    const presentation = Number(item.presentation) || 0;
    if (presentation <= 1) return null;

    const unit = item.unit_of_measure || "und";
    const packName = item.pack_unit_name || "paq";
    const purchaseUnit = item.purchase_unit_name || "Display";
    const innerUnits = Number(item.units_per_inner_pack) || 1;
    const totalUnits = Math.round(stock * presentation);
    if (totalUnits <= 0) return null;

    const fullPackages = Math.floor(totalUnits / presentation);
    const remainder = totalUnits % presentation;

    if (innerUnits > 1) {
      const fullPurchaseUnits = Math.floor(fullPackages / innerUnits);
      const remainderPacks = fullPackages % innerUnits;
      if (fullPurchaseUnits > 0 && remainderPacks > 0) {
        return `${fullPurchaseUnits} ${purchaseUnit} + ${remainderPacks} ${packName}${remainder > 0 ? ` + ${remainder} ${unit}` : ""}`;
      }
      if (fullPurchaseUnits > 0 && remainder === 0) {
        return `${fullPurchaseUnits} ${purchaseUnit} (${fullPackages} ${packName}s)`;
      }
    }

    if (fullPackages > 0 && remainder > 0) {
      return `${fullPackages} ${packName} + ${remainder} ${unit}`;
    }
    if (fullPackages > 0) {
      return `${fullPackages} ${packName} ${fullPackages === 1 ? "completo" : "completos"}`;
    }
    return `0 ${packName} (${remainder} ${unit} abierto)`;
  };

  const formatStock = (item, customStock = null) => formatPrimaryStock(item, customStock);

  /**
   * Calcula el precio de venta aplicando IVA cuando corresponde.
   */
  const calculateSalePriceWithIva = (product) => {
    const isCopPrice = isRestaurant.value && Boolean(product.sale_price_cop);
    const basePrice = isRestaurant.value
      ? Number(product.sale_price_cop || 0)
      : Number(product.sale_price || 0);
    const finalPrice = product.iva == 1 ? basePrice * 1.16 : basePrice;
    return { price: finalPrice, isAlreadyConverted: isCopPrice };
  };

  /**
   * Convierte y formatea un precio según la moneda configurada (USD, COP con redondeo comercial, BS).
   */
  const formatPriceWithCurrency = (price, isAlreadyConverted = false) => {
    const numPrice = Number(price);
    if (isNaN(numPrice)) return "—";

    const currency = brandingStore.settings?.default_currency || "USD";

    if (isAlreadyConverted || currency === "USD") {
      return formatCurrency(numPrice, currency);
    }

    const rates = Array.isArray(brandingStore.exchangeRates) ? brandingStore.exchangeRates : [];

    if (currency === "COP") {
      const copObj = rates.find((r) => r && r.currency_code === "COP")
        || rates.find((r) => r && r.currency_code === "COPC");
      const copRate = Number(copObj?.rate || 4000);
      const rawCop = numPrice * copRate;
      if (rawCop > 0 && rawCop < 100) {
        return formatCurrency(Math.round(rawCop), "COP");
      }
      const cleanInt = Math.round(rawCop);
      const rounded = cleanInt % 100 === 0 ? cleanInt : Math.ceil(cleanInt / 100) * 100;
      return formatCurrency(rounded, "COP");
    }

    if (currency === "BS" || currency === "Bs") {
      const bsObj = rates.find((r) => r && r.currency_code === "BS");
      const bsRate = Number(bsObj?.rate || 1);
      return formatCurrency(numPrice * bsRate, "BS");
    }

    return formatCurrency(numPrice, currency);
  };

  /**
   * Obtiene las ubicaciones únicas del producto desde lotes o campo directo.
   */
  const getProductLocations = (item) => {
    if (item.lot_locations && Array.isArray(item.lot_locations) && item.lot_locations.length > 0) {
      return item.lot_locations.filter(Boolean);
    }
    if (item.lots && Array.isArray(item.lots)) {
      const locs = item.lots.map((l) => l.location).filter((l) => l && String(l).trim() !== "");
      return [...new Set(locs)];
    }
    if (item.location) {
      return [item.location];
    }
    return [];
  };

  /**
   * Calcula la fecha de próximo vencimiento vigente entre los lotes del producto.
   */
  const nextExpirationDate = (product) => {
    if (!product.lots || !Array.isArray(product.lots) || product.lots.length === 0) return "N/A";
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const validLots = product.lots.filter((lot) => {
      if (!lot.expiration_date) return false;
      if ((lot.status || "available") !== "available") return false;
      if (Number(lot.quantity) <= 0) return false;
      const expirationDate = parseLocalDate(lot.expiration_date);
      return expirationDate !== null && expirationDate >= today;
    });
    if (validLots.length === 0) return product.ultima_fecha_vencimiento || "EXPIRADO";
    validLots.sort((a, b) => parseLocalDate(a.expiration_date) - parseLocalDate(b.expiration_date));
    const closestDate = parseLocalDate(validLots[0].expiration_date);
    return formatDateSimple(closestDate);
  };

  /**
   * Agrupa lotes equivalentes por número de lote, fecha de vencimiento, ubicación y estado.
   */
  const getMergedLots = (lots) => {
    if (!Array.isArray(lots) || lots.length === 0) return [];

    const map = new Map();
    for (const lot of lots) {
      if (!lot) continue;
      const lotNum = String(lot.lot_number || "").trim();
      const expDate = String(lot.expiration_date || "").split("T")[0].trim();
      const loc = String(lot.location || "").trim();
      const status = String(lot.status || "available").trim().toLowerCase();
      const key = `${lotNum}|${expDate}|${loc}|${status}`;

      if (map.has(key)) {
        const existing = map.get(key);
        existing.quantity = (Number(existing.quantity) || 0) + (Number(lot.quantity) || 0);
        if (!existing.status_reason && lot.status_reason) {
          existing.status_reason = lot.status_reason;
        }
      } else {
        map.set(key, {
          id: lot.id,
          lot_number: lot.lot_number,
          expiration_date: lot.expiration_date,
          location: lot.location,
          status,
          status_reason: lot.status_reason ?? null,
          quantity: Number(lot.quantity) || 0,
        });
      }
    }

    const result = Array.from(map.values());
    const positiveLots = result.filter((l) => l.quantity > 0);
    return positiveLots.length > 0 ? positiveLots : result;
  };

  return {
    isPharmacy,
    isRestaurant,
    isMiniMarket,
    isSportsRental,
    isSaasAdmin,
    showStock,
    showExpirations,
    showLots,
    showLocations,
    getStockColor,
    formatPrimaryStock,
    formatSecondaryStock,
    formatStock,
    calculateSalePriceWithIva,
    formatPriceWithCurrency,
    getProductLocations,
    nextExpirationDate,
    getMergedLots,
  };
}
