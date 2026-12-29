// Plantilla inicial de contacto por WhatsApp para potenciales clientes SaaS (TovaERP).
export const LEAD_WHATSAPP_MESSAGE_1 =
  'Hola{{nombre_saludo}}, te escribo de TovaERP. Vi que gestionas {{farmacia}} y me gustaría mostrarte en 5 minutos cómo ayudamos a farmacias a controlar vencimientos, compras por proveedor, cierres de caja y facturación fiscal sin complicaciones. ¿Te parece si te envío un video corto o agendamos una demo rápida?'

/**
 * Construye el texto del Mensaje 1 sustituyendo nombre de la persona y de la farmacia.
 *
 * @param {Object|null|undefined} lead
 * @returns {string}
 */
export const buildLeadMessage1 = lead => {
  const owner = String(lead?.owner_name || '').trim()
  const pharmacy = String(lead?.pharmacy_name || '').trim() || 'tu farmacia'
  const greeting = owner ? ` ${owner}` : ''

  return LEAD_WHATSAPP_MESSAGE_1
    .replace('{{nombre_saludo}}', greeting)
    .replace('{{farmacia}}', pharmacy)
}

/**
 * Convierte un teléfono venezolano válido en formato internacional (58...) para wa.me.
 *
 * @param {string|null|undefined} rawPhone
 * @returns {string|null}
 */
export const normalizeWhatsAppDigits = rawPhone => {
  const digits = String(rawPhone || '').replace(/\D+/g, '')
  if (!digits) return null

  if (/^58(412|414|416|422|424|426)\d{7}$/.test(digits)) {
    return digits
  }

  if (/^0(412|414|416|422|424|426)\d{7}$/.test(digits)) {
    return `58${digits.slice(1)}`
  }

  if (/^(412|414|416|422|424|426)\d{7}$/.test(digits)) {
    return `58${digits}`
  }

  return null
}

/**
 * Devuelve todos los teléfonos únicos de un lead (principal, secundario y adicionales).
 *
 * @param {Object|null|undefined} lead
 * @returns {Array<{phone: string, label: string, waUrl: string|null, telUrl: string}>}
 */
export const getLeadPhoneEntries = lead => {
  if (!lead) return []

  const candidates = [
    { phone: lead.phone, label: 'Principal' },
    { phone: lead.phone_secondary, label: 'Secundario' },
    ...(Array.isArray(lead.additional_phones) ? lead.additional_phones : []).map((p, idx) => ({
      phone: p,
      label: `Adicional #${idx + 1}`,
    })),
  ]

  const seen = new Set()
  const message = encodeURIComponent(buildLeadMessage1(lead))
  const entries = []

  for (const item of candidates) {
    const clean = String(item.phone || '').trim()
    const key = clean.replace(/\D+/g, '')
    if (!key || seen.has(key)) continue
    seen.add(key)

    const waDigits = normalizeWhatsAppDigits(clean)
    entries.push({
      phone: clean,
      label: item.label,
      waUrl: waDigits ? `https://wa.me/${waDigits}?text=${message}` : null,
      telUrl: `tel:${clean}`,
    })
  }

  return entries
}

/**
 * Construye el enlace principal de WhatsApp del lead con el Mensaje 1 listo para enviar.
 *
 * @param {Object|null|undefined} lead
 * @returns {string|null}
 */
export const getLeadPrimaryWhatsAppUrl = lead => {
  const explicitDigits = String(lead?.whatsapp || '').replace(/\D+/g, '')
  const message = encodeURIComponent(buildLeadMessage1(lead))

  if (explicitDigits) {
    return `https://wa.me/${explicitDigits}?text=${message}`
  }

  const withWa = getLeadPhoneEntries(lead).find(entry => Boolean(entry.waUrl))

  return withWa?.waUrl || null
}
