import bi from './bi'
import configuration from './configuration'
import crm from './crm'
import cyclicInventory from './cyclicInventory'
import finances from './finances'
import fiscal from './fiscal'
import home from './home'
import saas from './saas'
import inventory from './inventory'
import invoice from './invoice'
import master from './master'
import productivity from './productivity'
import rrhh from './rrhh'
import suppliers from './suppliers'
import tpv from './tpv'
import reservations from './reservations'
import restaurant from './restaurant'
import telegram from './telegram'
import bots from './bots'

export default [
  ...home,
  ...saas,
  ...inventory,
  ...cyclicInventory,
  ...restaurant,
  ...tpv,
  ...crm,
  ...rrhh,
  ...finances,
  ...fiscal,
  ...suppliers,
  ...invoice,
  ...productivity,
  ...bi,
  ...configuration,
  ...reservations,
  ...telegram,
  ...bots,
  ...master,
]
