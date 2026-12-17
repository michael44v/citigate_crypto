// Crypto deposit/withdrawal configuration.
// Replace the placeholder addresses with your real wallet addresses.
export const CRYPTO_ASSETS = [
  {
    symbol: 'BTC',
    name: 'Bitcoin',
    network: 'Bitcoin',
    address: 'bc1q6mjp379hc6luvpph8tft3l5sf3fy9gwsz4xt8e',
    color: '#f7931a',
  },
  {
    symbol: 'USDT',
    name: 'Tether USD',
    network: 'ERC20 (Ethereum)',
    address: '0x78C5e8BCb5e33d83d93f65463B4cc6F6773d18AE',
    color: '#26a17b',
  },
  {
    symbol: 'BNB',
    name: 'BNB',
    network: 'BEP20 (BSC)',
    address: '0x19eA90b68255568265C54793bbf8B153E325A8c7',
    color: '#f3ba2f',
  },
];

export const getAsset = (symbol) => CRYPTO_ASSETS.find((a) => a.symbol === symbol) || CRYPTO_ASSETS[0];
