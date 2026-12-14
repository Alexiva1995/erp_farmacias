import { formatCurrency } from './currencyFormatter';

/**
 * Extrae la porción YYYY-MM-DD de una fecha sin conversión a hora local UTC.
 * @param {string|Date} dateValue
 * @returns {string}
 */
export const extractDateOnly = (dateValue) => {
  if (!dateValue) return "";
  if (dateValue instanceof Date) {
    if (isNaN(dateValue.getTime())) return "";
    const year = dateValue.getFullYear();
    const month = String(dateValue.getMonth() + 1).padStart(2, "0");
    const day = String(dateValue.getDate()).padStart(2, "0");
    return `${year}-${month}-${day}`;
  }
  const str = String(dateValue).trim();
  const match = str.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (match) {
    return `${match[1]}-${match[2]}-${match[3]}`;
  }
  return "";
};

/**
 * Parsea una fecha YYYY-MM-DD (o timestamp ISO/SQL) a Date en medianoche local sin desfase UTC.
 * @param {string|Date} dateValue
 * @returns {Date|null}
 */
export const parseLocalDate = (dateValue) => {
  if (!dateValue) return null;
  if (dateValue instanceof Date) {
    if (isNaN(dateValue.getTime())) return null;
    return new Date(dateValue.getFullYear(), dateValue.getMonth(), dateValue.getDate());
  }
  const dateOnly = extractDateOnly(dateValue);
  if (dateOnly) {
    const [year, month, day] = dateOnly.split("-").map(Number);
    const localDate = new Date(year, month - 1, day);
    return isNaN(localDate.getTime()) ? null : localDate;
  }
  const fallback = new Date(dateValue);
  if (isNaN(fallback.getTime())) return null;
  return new Date(fallback.getFullYear(), fallback.getMonth(), fallback.getDate());
};

/**
 * Formatea una fecha a YYYY-MM-DD (sin corrimiento de zona horaria).
 * @param {string|Date} dateString 
 * @returns {string}
 */
export const formatDateSimple = (dateString) => {
  if (!dateString) return "N/A";
  try {
    const dateOnly = extractDateOnly(dateString);
    if (dateOnly) return dateOnly;
    const date = new Date(dateString);
    if (isNaN(date.getTime())) return "Fecha inválida";
    const year = date.getFullYear();
    const month = (date.getMonth() + 1).toString().padStart(2, "0");
    const day = date.getDate().toString().padStart(2, "0");
    return `${year}-${month}-${day}`;
  } catch (error) {
    return "Fecha inválida";
  }
};

/**
 * Formatea un precio a formato moneda bolivares/dólares/pesos.
 * @param {number} price 
 * @param {string|null} currency 
 * @returns {string}
 */
export const formatPrice = (price, currency = null) => {
  return formatCurrency(price, currency || 'USD');
};

/**
 * Formatea un stock total sumando las cantidades de los lotes.
 * @param {Object} product 
 * @returns {number}
 */
export const calculateStock = (product) => {
  if (!product.lots || !Array.isArray(product.lots)) return 0;
  return product.lots.reduce((sum, lot) => sum + Number(lot.quantity || 0), 0);
};

/**
 * Formatea un string de mes YYYY-MM a "Mes Año" (ej. "Enero 2025").
 * @param {string} monthStr 
 * @returns {string}
 */
export const formatMonth = (monthStr) => {
  if (!monthStr) return "";
  const [year, month] = monthStr.split("-");
  return new Date(year, month - 1).toLocaleString("es-CO", {
    month: "long",
    year: "numeric",
  });
};

/**
 * Calcula el stock válido excluyendo lotes vencidos.
 * @param {Object} product 
 * @returns {number}
 */
export const calculateValidStock = (product) => {
  if (!product.lots || !Array.isArray(product.lots)) return 0;
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  return product.lots
    .filter((lot) => {
      const expDate = parseLocalDate(lot.expiration_date);
      return expDate && expDate >= today;
    })
    .reduce((sum, lot) => sum + Number(lot.quantity || 0), 0);
};

/**
 * Obtiene la fecha de próximo vencimiento válida.
 * @param {Object} product 
 * @returns {string} (YYYY-MM-DD o mensaje informativo)
 */
export const nextExpirationDate = (product) => {
  if (!product.lots || !Array.isArray(product.lots) || product.lots.length === 0) return "N/A";
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const validLots = product.lots.filter((lot) => {
    const expirationDate = parseLocalDate(lot.expiration_date);
    return expirationDate && expirationDate >= today;
  });
  if (validLots.length === 0) return "Todos expiraron";
  validLots.sort((a, b) => parseLocalDate(a.expiration_date) - parseLocalDate(b.expiration_date));
  return extractDateOnly(validLots[0].expiration_date) || formatDateSimple(validLots[0].expiration_date);
};

/**
 * Formatea un número con separadores de miles y decimales configurables.
 * @param {number|string} value 
 * @param {number} decimals 
 * @returns {string}
 */
export const formatNumber = (value, decimals = 0) => {
  const num = Number(value);
  if (isNaN(num)) return "0";
  return new Intl.NumberFormat("es-CO", {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  }).format(num);
};
