import { ref, computed, onMounted, watch } from 'vue'
import axios from '@/plugins/axios'
import { toast } from '@/plugins/sweetalert'
import { roundUpToNearestHundred } from '@/utils/roundUpToNearesHundred.js'

export function useTpvCheckoutCalculations(props, payments, brandingStore) {
  const storedBs = Number(localStorage.getItem('tpv_offline_rate_bs')) || 45.50
  const storedCop = Number(localStorage.getItem('tpv_offline_rate_cop')) || 4100
  const fallbackRates = {
    USD: { BS: storedBs, COP: storedCop },
    BS: { USD: 1 / storedBs, COP: storedCop / storedBs },
    COP: { USD: 1 / storedCop, BS: storedBs / storedCop },
  }

  const exchangeRates = ref(fallbackRates)
  const ratesLoaded = ref(true)

  const isCredit = (value) => value === 'credit'
  const isCashMethod = (method) => !!method && (method === 'cash' || method.startsWith('cash_'))

  const isCashea = (value) => value === 'cashea'

  const requiresReference = (method, currency) => {
    if (isCashMethod(method)) return false
    if (isCredit(method)) return false
    if (method === 'cashea') return false
    if (method === 'balance') return false
    return true
  }

  function roundToTwoDecimalPlaces(num) {
    if (!num || isNaN(num)) return 0
    return Math.round((Number(num) + Number.EPSILON) * 100) / 100
  }

  const appliesSpecialTax = computed(() => {
    const isFiscalActive = brandingStore?.settings?.fiscal_mode === 'activa'
    return (
      isFiscalActive &&
      props.isSpecialTaxpayer &&
      (props.selectedCurrency === 'USD' || props.selectedCurrency === 'COP')
    )
  })

  const specialTaxAmount = computed(() => {
    if (!appliesSpecialTax.value) return 0
    let tax = props.totalAmount * 0.03
    if (props.selectedCurrency === 'COP') {
      tax = Math.ceil(tax / 100) * 100
    }
    return tax
  })

  const getEffectiveRate = (fromCurrency, toCurrency) => {
    if (fromCurrency === toCurrency) return 1
    const rates = exchangeRates.value?.[fromCurrency]
    if (!rates) return 0
    return rates[toCurrency] || 0
  }

  const getCopChangeRate = () => {
    const copcRate = getEffectiveRate('USD', 'COPC')
    if (copcRate > 0) return copcRate
    return getEffectiveRate('USD', 'COP')
  }

  const totalPaidAmount = computed(() => {
    let currentSum = 0
    payments.value.forEach((payment) => {
      let amount = Number(payment.amount) || 0
      const rate = getEffectiveRate(payment.currency, props.selectedCurrency)
      if (rate > 0 || payment.currency === props.selectedCurrency) {
        currentSum = roundToTwoDecimalPlaces(currentSum + amount * rate)
      }
    })
    return currentSum
  })

  const fetchExchangeRates = async () => {
    if (!navigator.onLine || props.isOffline) {
      const sBs = Number(localStorage.getItem('tpv_offline_rate_bs')) || 45.50
      const sCop = Number(localStorage.getItem('tpv_offline_rate_cop')) || 4100
      exchangeRates.value = {
        USD: { BS: sBs, COP: sCop },
        BS: { USD: 1 / sBs, COP: sCop / sBs },
        COP: { USD: 1 / sCop, BS: sBs / sCop },
      }
      ratesLoaded.value = true
      return
    }

    try {
      const response = await axios.get('/public/exchange-rates')
      if (response.status !== 200) {
        throw new Error(`HTTP error! Status: ${response.status}`)
      }

      const apiRates = response.data
      const formattedRates = {}

      apiRates.forEach((rateItem) => {
        const currencyCode = rateItem.currency_code
        const rateValue = parseFloat(rateItem.rate)

        if (!formattedRates['USD']) formattedRates['USD'] = {}
        formattedRates['USD'][currencyCode] = rateValue
        if (!formattedRates[currencyCode]) formattedRates[currencyCode] = {}
        if (rateValue !== 0) {
          formattedRates[currencyCode]['USD'] = 1 / rateValue
        }

        if (formattedRates['COP'] && formattedRates['BS']) {
          formattedRates['COP']['BS'] = parseFloat(
            (formattedRates['COP']['USD'] * formattedRates['USD']['BS']).toFixed(9)
          )
          formattedRates['BS']['COP'] = parseFloat(
            (formattedRates['BS']['USD'] * formattedRates['USD']['COP']).toFixed(9)
          )
        }
      })

      const tpvRateType = brandingStore.settings?.tpv_rate_type
      if (formattedRates['USD']) {
        if (tpvRateType === 'binance' && formattedRates['USD']['BINANCE']) {
          formattedRates['USD']['BS'] = formattedRates['USD']['BINANCE']
        } else if (tpvRateType === 'eur' && formattedRates['USD']['EUR']) {
          formattedRates['USD']['BS'] = formattedRates['USD']['EUR']
        } else if (tpvRateType === 'bcv' && formattedRates['USD']['BCV']) {
          formattedRates['USD']['BS'] = formattedRates['USD']['BCV']
        } else if (!tpvRateType && formattedRates['USD']['EUR']) {
          formattedRates['USD']['BS'] = formattedRates['USD']['EUR']
        }
        if (formattedRates['BS']) {
          formattedRates['BS']['USD'] = 1 / formattedRates['USD']['BS']
        }
        if (formattedRates['COP']) {
          formattedRates['COP']['BS'] =
            parseFloat(formattedRates['USD']['BS']) /
            parseFloat(formattedRates['USD']['COP'])
          formattedRates['BS']['COP'] =
            parseFloat(formattedRates['USD']['COP']) /
            parseFloat(formattedRates['USD']['BS'])
        }
      }

      exchangeRates.value = formattedRates
      ratesLoaded.value = true
    } catch (error) {
      const sBs = Number(localStorage.getItem('tpv_offline_rate_bs')) || 45.50
      const sCop = Number(localStorage.getItem('tpv_offline_rate_cop')) || 4100
      exchangeRates.value = {
        USD: { BS: sBs, COP: sCop },
        BS: { USD: 1 / sBs, COP: sCop / sBs },
        COP: { USD: 1 / sCop, BS: sBs / sCop },
      }
      ratesLoaded.value = true
    }
  }

  onMounted(() => {
    fetchExchangeRates()
  })

  watch(
    () => props.isDialogVisible,
    (visible) => {
      if (visible) {
        fetchExchangeRates()
      }
    },
    { immediate: true }
  )

  const roundedTotalAmountToPay = computed(() => {
    let baseAmount = props.totalAmount
    if (appliesSpecialTax.value) {
      baseAmount += specialTaxAmount.value
    }
    if (props.selectedCurrency === 'COP') {
      return roundUpToNearestHundred(baseAmount)
    }
    return roundToTwoDecimalPlaces(baseAmount)
  })

  const remainingAmount = computed(() => {
    let totalWithDiscount = props.totalAmount
    if (appliesSpecialTax.value) {
      totalWithDiscount += specialTaxAmount.value
    }

    const rawDifference = totalWithDiscount - totalPaidAmount.value
    if (rawDifference < 0) return 0

    if (props.selectedCurrency === 'COP') {
      return roundUpToNearestHundred(rawDifference)
    }
    return roundToTwoDecimalPlaces(rawDifference)
  })

  const getConvertedRemainingAmount = (currency) => {
    const baseCurrency = props.selectedCurrency
    let targetCurrency = currency ? String(currency).toUpperCase().trim() : ''
    const match = targetCurrency.match(/(USD|COP|BS)/)
    if (match) targetCurrency = match[1]

    if (baseCurrency === targetCurrency) {
      return remainingAmount.value
    }

    if (!ratesLoaded.value) return 0

    // 1. Si la moneda base del pedido es USD
    if (baseCurrency === 'USD') {
      const rateKey = targetCurrency === 'COP' ? 'COP' : targetCurrency
      const usdRates = exchangeRates.value?.['USD']
      const rate = usdRates ? (usdRates[rateKey] || 0) : 0
      if (rate <= 0) return 0
      const result = remainingAmount.value * rate
      const finalVal = targetCurrency === 'COP' ? roundUpToNearestHundred(result) : roundToTwoDecimalPlaces(result)

      console.warn(`[TPV DEBUG RESTANTE] Moneda: ${targetCurrency} | Restante USD: ${remainingAmount.value} | Tasa Usada (${rateKey}): ${rate} | Resultado: ${finalVal}`)

      return finalVal
    }

    // 2. Si la moneda objetivo es USD
    if (targetCurrency === 'USD') {
      const rateToUsd = getEffectiveRate(baseCurrency, 'USD')
      if (rateToUsd > 0) {
        return roundToTwoDecimalPlaces(remainingAmount.value * rateToUsd)
      }
      const rateFromUsd = getEffectiveRate('USD', baseCurrency)
      if (rateFromUsd > 0) {
        return roundToTwoDecimalPlaces(remainingAmount.value / rateFromUsd)
      }
      return 0
    }

    // 3. Conversiones entre otras monedas pivotando a USD
    let rateToUsd = getEffectiveRate(baseCurrency, 'USD')
    if (rateToUsd <= 0) {
      const rateFromUsd = getEffectiveRate('USD', baseCurrency)
      if (rateFromUsd > 0) rateToUsd = 1 / rateFromUsd
    }
    const remainingInUsd = remainingAmount.value * rateToUsd
    const rateUsdToTarget = getEffectiveRate('USD', targetCurrency)
    const result = remainingInUsd * rateUsdToTarget

    if (targetCurrency === 'COP') {
      return roundUpToNearestHundred(result)
    }
    return roundToTwoDecimalPlaces(result)
  }

  // Verifica si el tenant tiene COP habilitado en su configuración de métodos de pago del TPV
  const isCopEnabled = computed(() => {
    let rawMethods = brandingStore?.settings?.tpv_payment_methods
    if (!rawMethods) return true
    if (typeof rawMethods === 'string') {
      try {
        rawMethods = JSON.parse(rawMethods)
      } catch {
        return true
      }
    }
    if (!rawMethods || typeof rawMethods !== 'object') return true
    const copConfig = rawMethods.COP
    if (!copConfig) return false
    if (copConfig.enabled === false) return false
    if (Array.isArray(copConfig.methods) && copConfig.methods.length === 0) return false
    return true
  })

  const changeAmountInCop = computed(() => {
    // Si el tenant no opera con COP y la orden no está en COP, no forzar vuelto en pesos
    if (props.selectedCurrency !== 'COP' && !isCopEnabled.value) {
      return 0
    }

    // Si la moneda del pedido es COP, el vuelto se calcula directamente en COP con la misma tasa
    if (props.selectedCurrency === 'COP') {
      const totalToPayCop = roundedTotalAmountToPay.value
      let totalPaidInCop = 0

      payments.value.forEach((payment) => {
        let amount = Number(payment.amount) || 0
        if (payment.currency === 'COP') {
          totalPaidInCop += amount
        } else if (payment.currency === 'USD') {
          const rateUsdToCop = getEffectiveRate('USD', 'COP')
          totalPaidInCop += amount * (rateUsdToCop > 0 ? rateUsdToCop : 1)
        } else {
          const rateToCop = getEffectiveRate(payment.currency, 'COP')
          if (rateToCop > 0) {
            totalPaidInCop += amount * rateToCop
          } else {
            const rateToUsd = getEffectiveRate(payment.currency, 'USD')
            const rateUsdToCop = getEffectiveRate('USD', 'COP')
            if (rateToUsd > 0 && rateUsdToCop > 0) {
              totalPaidInCop += amount * rateToUsd * rateUsdToCop
            }
          }
        }
      })

      const diffCop = totalPaidInCop - totalToPayCop
      if (diffCop <= 0) return 0
      return roundUpToNearestHundred(diffCop)
    }

    let totalPaidInUsd = 0
    let totalPaidInCop = 0

    payments.value.forEach((payment) => {
      let amount = Number(payment.amount) || 0
      if (payment.currency === 'COP') {
        totalPaidInCop += amount
      } else if (payment.currency === 'USD') {
        totalPaidInUsd += amount
      } else {
        const rateToUsd = getEffectiveRate(payment.currency, 'USD')
        if (rateToUsd > 0) {
          totalPaidInUsd += amount * rateToUsd
        }
      }
    })

    const totalToPayUsd = props.totalAmount + (appliesSpecialTax.value ? specialTaxAmount.value : 0)

    // Caso 1: Los pagos en USD superan el total de la orden -> Usar tasa COPC
    if (totalPaidInUsd > totalToPayUsd) {
      const copChangeRate = getCopChangeRate()
      const changeInUsd = totalPaidInUsd - totalToPayUsd
      const changeInCopFromUsd = changeInUsd * copChangeRate
      const totalCopChange = totalPaidInCop + changeInCopFromUsd
      if (totalCopChange <= 0) return 0
      return roundUpToNearestHundred(totalCopChange)
    }

    // Caso 2: Los pagos en USD NO superan la orden -> Calcular restante en COP con tasa estándar y obtener vuelto sobre pagos en COP
    const remainingUsdToPay = Math.max(0, totalToPayUsd - totalPaidInUsd)
    const standardCopRate = getEffectiveRate('USD', 'COP')
    const remainingCopToPay = roundUpToNearestHundred(remainingUsdToPay * standardCopRate)
    const diffCop = totalPaidInCop - remainingCopToPay
    if (diffCop <= 0) return 0
    return roundUpToNearestHundred(diffCop)
  })

  const changeAmount = computed(() => {
    if (props.selectedCurrency === 'COP') {
      return changeAmountInCop.value
    }

    let totalPaidInUsd = 0
    payments.value.forEach((payment) => {
      let amount = Number(payment.amount) || 0
      if (payment.currency === 'USD') {
        totalPaidInUsd += amount
      } else if (payment.currency !== 'COP') {
        const rateToUsd = getEffectiveRate(payment.currency, 'USD')
        if (rateToUsd > 0) totalPaidInUsd += amount * rateToUsd
      }
    })
    const totalToPayUsd = props.totalAmount + (appliesSpecialTax.value ? specialTaxAmount.value : 0)

    const isUsdSurplus = totalPaidInUsd > totalToPayUsd
    const effectiveRate = isUsdSurplus ? getCopChangeRate() : getEffectiveRate('USD', 'COP')

    if (effectiveRate > 0 && changeAmountInCop.value > 0) {
      return roundToTwoDecimalPlaces(changeAmountInCop.value / effectiveRate)
    }
    const diff = totalPaidAmount.value - roundedTotalAmountToPay.value
    return Math.max(0, roundToTwoDecimalPlaces(diff))
  })

  const changeAmountInUsd = computed(() => {
    if (props.selectedCurrency === 'USD') {
      return changeAmount.value
    }
    const rateToUsd = getEffectiveRate(props.selectedCurrency, 'USD')
    if (rateToUsd > 0) {
      return roundToTwoDecimalPlaces(changeAmount.value * rateToUsd)
    }
    const rateFromUsd = getEffectiveRate('USD', props.selectedCurrency)
    if (rateFromUsd > 0) {
      return roundToTwoDecimalPlaces(changeAmount.value / rateFromUsd)
    }
    return 0
  })

  const showChangeAmount = computed(() => {
    const hasRelevantCashPayment = Array.isArray(payments.value) && payments.value.some(
      (payment) =>
        (payment.method === 'cash_usd' && payment.currency === 'USD') ||
        (payment.method === 'cash_bs' && payment.currency === 'BS') ||
        (payment.method === 'cash_cop' && payment.currency === 'COP') ||
        (payment.method === 'cash')
    )
    return hasRelevantCashPayment && (props.selectedCurrency === 'COP' ? changeAmountInCop.value > 0 : changeAmount.value > 0)
  })

  const changeAmountInBs = computed(() => {
    if (props.selectedCurrency === 'BS') {
      return changeAmount.value
    }
    const bsRate = getEffectiveRate('USD', 'BS')
    if (bsRate > 0 && changeAmountInUsd.value > 0) {
      return roundToTwoDecimalPlaces(changeAmountInUsd.value * bsRate)
    }
    return 0
  })

  // Modo de vuelto: 'COP', 'BS', 'USD', 'MIXED'
  const changeCurrencyMode = ref('COP')
  // Moneda secundaria del vuelto mixto: 'COP' o 'BS'
  const mixedChangeTargetCurrency = ref('COP')
  const customChangeUsdDelivered = ref(0)

  // Establecer modo de vuelto
  const setChangeCurrencyMode = (mode) => {
    changeCurrencyMode.value = mode
    if (mode === 'USD') {
      customChangeUsdDelivered.value = changeAmountInUsd.value
    } else if (mode === 'MIXED') {
      customChangeUsdDelivered.value = Math.floor(changeAmountInUsd.value)
    } else {
      customChangeUsdDelivered.value = 0
    }
  }

  const setMixedChangeTargetCurrency = (currency) => {
    mixedChangeTargetCurrency.value = currency === 'BS' ? 'BS' : 'COP'
  }

  // Establecer monto USD entregado
  const setCustomChangeUsdDelivered = (val) => {
    const num = Math.max(0, parseFloat(val) || 0)
    const maxUsd = changeAmountInUsd.value
    customChangeUsdDelivered.value = num > maxUsd ? maxUsd : num
  }

  // USD a entregar efectivamente
  const effectiveChangeDeliveredUsd = computed(() => {
    if (changeCurrencyMode.value === 'COP' || changeCurrencyMode.value === 'BS') {
      return 0
    }
    const delivered = Number(customChangeUsdDelivered.value) || 0
    return Math.min(changeAmountInUsd.value, Math.max(0, roundToTwoDecimalPlaces(delivered)))
  })

  // BS a entregar efectivamente
  const effectiveChangeDeliveredBs = computed(() => {
    if (changeCurrencyMode.value === 'BS') {
      return changeAmountInBs.value
    }
    if (changeCurrencyMode.value === 'MIXED' && mixedChangeTargetCurrency.value === 'BS') {
      const usdDelivered = effectiveChangeDeliveredUsd.value
      const remainingUsdChange = Math.max(0, roundToTwoDecimalPlaces(changeAmountInUsd.value - usdDelivered))
      if (remainingUsdChange <= 0.001) {
        return 0
      }
      const bsRate = getEffectiveRate('USD', 'BS')
      return bsRate > 0 ? roundToTwoDecimalPlaces(remainingUsdChange * bsRate) : 0
    }
    return 0
  })

  // COP a entregar efectivamente
  const effectiveChangeDeliveredCop = computed(() => {
    if (changeCurrencyMode.value === 'BS') {
      return 0
    }
    if (changeCurrencyMode.value === 'MIXED' && mixedChangeTargetCurrency.value === 'BS') {
      return 0
    }
    if (changeCurrencyMode.value === 'COP') {
      return changeAmountInCop.value
    }

    const usdDelivered = effectiveChangeDeliveredUsd.value
    const remainingUsdChange = Math.max(0, roundToTwoDecimalPlaces(changeAmountInUsd.value - usdDelivered))

    if (remainingUsdChange <= 0.001) {
      return 0
    }

    const copRate = getCopChangeRate()
    const copAmount = remainingUsdChange * copRate
    return roundUpToNearestHundred(copAmount)
  })

  // Modo manual combinado (permite indicar exactamente lo entregado en USD, COP y BS por falta de sencillo)
  const manualChangeUsd = ref(0)
  const manualChangeCop = ref(0)
  const manualChangeBs = ref(0)

  const setManualChangeUsd = (val) => {
    manualChangeUsd.value = Math.max(0, roundToTwoDecimalPlaces(parseFloat(val) || 0))
  }

  const setManualChangeCop = (val) => {
    manualChangeCop.value = Math.max(0, Math.round(parseFloat(val) || 0))
  }

  const setManualChangeBs = (val) => {
    manualChangeBs.value = Math.max(0, roundToTwoDecimalPlaces(parseFloat(val) || 0))
  }

  const manualChangeTotalInUsd = computed(() => {
    const usd = Number(manualChangeUsd.value) || 0
    const cop = Number(manualChangeCop.value) || 0
    const bs = Number(manualChangeBs.value) || 0
    const copRate = getCopChangeRate()
    const bsRate = getEffectiveRate('USD', 'BS')
    const copInUsd = (cop > 0 && copRate > 0) ? (cop / copRate) : 0
    const bsInUsd = (bs > 0 && bsRate > 0) ? (bs / bsRate) : 0
    return roundToTwoDecimalPlaces(usd + copInUsd + bsInUsd)
  })

  const manualChangeSurplusUsd = computed(() => {
    return Math.max(0, roundToTwoDecimalPlaces(changeAmountInUsd.value - manualChangeTotalInUsd.value))
  })

  const manualChangeExceedsTotal = computed(() => {
    return manualChangeTotalInUsd.value > (changeAmountInUsd.value + 0.01)
  })

  // Completa el vuelto sugerido restante en la moneda indicada
  const fillManualChangeRemaining = (currency) => {
    const currentRemainingUsd = Math.max(0, roundToTwoDecimalPlaces(changeAmountInUsd.value - manualChangeTotalInUsd.value))
    if (currency === 'USD') {
      manualChangeUsd.value = roundToTwoDecimalPlaces((Number(manualChangeUsd.value) || 0) + currentRemainingUsd)
    } else if (currency === 'COP') {
      const copRate = getCopChangeRate()
      if (copRate > 0) {
        const addedCop = Math.floor((currentRemainingUsd * copRate) / 100) * 100
        manualChangeCop.value = Math.max(0, (Number(manualChangeCop.value) || 0) + addedCop)
      }
    } else if (currency === 'BS') {
      const bsRate = getEffectiveRate('USD', 'BS')
      if (bsRate > 0) {
        manualChangeBs.value = roundToTwoDecimalPlaces((Number(manualChangeBs.value) || 0) + (currentRemainingUsd * bsRate))
      }
    }
  }

  watch(
    () => changeAmountInUsd.value,
    (newVal) => {
      if (changeCurrencyMode.value === 'USD') {
        customChangeUsdDelivered.value = newVal
      } else if (changeCurrencyMode.value === 'MIXED') {
        customChangeUsdDelivered.value = Math.floor(newVal)
      }
      if (newVal <= 0) {
        manualChangeUsd.value = 0
        manualChangeCop.value = 0
        manualChangeBs.value = 0
      }
    }
  )

  return {
    exchangeRates,
    ratesLoaded,
    isCredit,
    isCashea,
    isCashMethod,
    requiresReference,
    roundToTwoDecimalPlaces,
    appliesSpecialTax,
    specialTaxAmount,
    getEffectiveRate,
    totalPaidAmount,
    fetchExchangeRates,
    roundedTotalAmountToPay,
    remainingAmount,
    getConvertedRemainingAmount,
    changeAmount,
    changeAmountInUsd,
    changeAmountInBs,
    changeAmountInCop,
    showChangeAmount,
    changeCurrencyMode,
    mixedChangeTargetCurrency,
    customChangeUsdDelivered,
    effectiveChangeDeliveredUsd,
    effectiveChangeDeliveredBs,
    effectiveChangeDeliveredCop,
    setChangeCurrencyMode,
    setMixedChangeTargetCurrency,
    setCustomChangeUsdDelivered,
    manualChangeUsd,
    manualChangeCop,
    manualChangeBs,
    manualChangeTotalInUsd,
    manualChangeSurplusUsd,
    manualChangeExceedsTotal,
    setManualChangeUsd,
    setManualChangeCop,
    setManualChangeBs,
    fillManualChangeRemaining,
  }
}
