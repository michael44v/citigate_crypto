// Crypto deposit/withdrawal configuration.
// Replace the placeholder addresses with your real wallet addresses.
export const CRYPTO_ASSETS = [
  {
    symbol: 'BTC',
    name: 'Bitcoin',
    network: 'Bitcoin',
    address: 'bc1qjt6ju5vzg4leg768nxr4ldaq0rccxdqqr6mtak',
    color: '#f7931a',
  },
  {
    symbol: 'USDT',
    name: 'Tether USD',
    network: 'BEP20 (BSC)',
    address: 'USDT_ADDRESS_TO_BE_PROVIDED',
    color: '#26a17b',
  },
  {
    symbol: 'BNB',
    name: 'BNB',
    network: 'BEP20 (BSC)',
    address: 'BNB_ADDRESS_TO_BE_PROVIDED',
    color: '#f3ba2f',
  },
];

export const getAsset = (symbol) => CRYPTO_ASSETS.find((a) => a.symbol === symbol) || CRYPTO_ASSETS[0];
