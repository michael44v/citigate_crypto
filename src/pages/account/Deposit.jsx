import React, { useState } from 'react';
import { Bitcoin, ArrowRight, ShieldCheck, Copy, CheckCircle2, Upload, Clock } from 'lucide-react';
import Button from '../../components/ui/Button';
import Input from '../../components/ui/Input';
import toast from 'react-hot-toast';
import api from '../../api/axios';
import { CRYPTO_ASSETS, getAsset } from '../../config/crypto';

const Deposit = () => {
  const [asset, setAsset] = useState('BTC');
  const [amount, setAmount] = useState('');
  const [txHash, setTxHash] = useState('');
  const [receiptFile, setReceiptFile] = useState(null);
  const [loading, setLoading] = useState(false);
  const [step, setStep] = useState(1); // 1: Choose coin & amount, 2: Send crypto & upload proof, 3: Submitted

  const selected = getAsset(asset);

  const copyToClipboard = (text) => {
    navigator.clipboard.writeText(text);
    toast.success('Address copied to clipboard');
  };

  const handleContinue = (e) => {
    e.preventDefault();
    if (!amount || parseFloat(amount) <= 0) return toast.error('Enter a valid amount');
    setStep(2);
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!receiptFile && !txHash.trim()) {
      return toast.error('Upload a payment receipt or enter the transaction hash');
    }

    setLoading(true);
    try {
      const receiptUrl = receiptFile ? URL.createObjectURL(receiptFile) : '';
      const res = await api.post('?action=deposit', {
        asset: selected.symbol,
        network: selected.network,
        amount: parseFloat(amount),
        tx_hash: txHash.trim(),
        receipt_url: receiptUrl
      });
      if (res.data.status === 'success') {
        toast.success('Crypto deposit submitted for admin review');
        setStep(3);
      } else {
        toast.error(res.data.message || 'Failed to submit deposit');
      }
    } catch (err) {
      toast.error(err.response?.data?.message || 'Failed to submit deposit');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="max-w-3xl mx-auto space-y-6">
      <div className="text-center mb-6">
        <h1 className="text-3xl font-bold text-chase-navy">Crypto Deposit</h1>
        <p className="text-gray-500">Send crypto to our wallet address. An admin will verify and credit your balance.</p>
      </div>

      <div className="bg-white rounded-3xl border border-chase-border shadow-xl overflow-hidden">
        {step === 1 && (
          <form onSubmit={handleContinue} className="p-8 space-y-8">
            <div className="space-y-4">
              <h3 className="font-bold text-chase-navy text-lg">Select Crypto Asset</h3>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                {CRYPTO_ASSETS.map((item) => (
                  <button
                    key={item.symbol}
                    type="button"
                    onClick={() => setAsset(item.symbol)}
                    className={`p-5 rounded-2xl border-2 transition-all text-left space-y-2 ${
                      asset === item.symbol
                        ? 'border-chase-blue bg-chase-light/30 ring-1 ring-chase-blue'
                        : 'border-gray-100 hover:border-chase-blue/50 bg-white'
                    }`}
                  >
                    <div
                      className="p-3 rounded-xl inline-flex items-center justify-center text-white font-black text-sm"
                      style={{ backgroundColor: item.color }}
                    >
                      <Bitcoin size={22} />
                    </div>
                    <div>
                      <p className="font-bold text-chase-navy">{item.symbol}</p>
                      <p className="text-xs text-gray-500">{item.name}</p>
                      <p className="text-[10px] text-gray-400 mt-0.5">{item.network}</p>
                    </div>
                  </button>
                ))}
              </div>
            </div>

            <div className="space-y-4 border-t border-gray-100 pt-6">
              <Input
                label="Amount to Deposit (USD)"
                type="number"
                placeholder="0.00"
                value={amount}
                onChange={(e) => setAmount(e.target.value)}
                required
              />
              <div className="bg-chase-light/50 p-4 rounded-xl flex gap-3 items-center border border-chase-border">
                <ShieldCheck className="text-chase-blue shrink-0" size={20} />
                <p className="text-xs text-chase-navy/70 font-medium">
                  Send the equivalent of ${amount || '0.00'} in {selected.symbol} ({selected.network}). Your deposit is credited after admin approval.
                </p>
              </div>
              <Button type="submit" className="w-full py-4 text-lg font-bold">
                Continue to {selected.symbol} Address <ArrowRight className="ml-2" size={20} />
              </Button>
            </div>
          </form>
        )}

        {step === 2 && (
          <div className="p-8 space-y-8 animate-fade-in">
            <div className="flex items-center justify-between border-b border-gray-100 pb-4">
              <div>
                <h2 className="text-2xl font-bold text-chase-navy">{selected.symbol} Deposit</h2>
                <p className="text-xs text-gray-500">
                  Send exactly <span className="font-bold text-chase-blue">${amount}</span> equivalent in {selected.symbol}
                </p>
              </div>
              <Button variant="ghost" onClick={() => setStep(1)} className="text-xs text-gray-500">Change</Button>
            </div>

            <div className="p-6 bg-gray-50 border border-gray-200 rounded-2xl space-y-4">
              <p className="text-xs text-gray-500 uppercase font-bold tracking-wider">
                {selected.name} Deposit Address ({selected.network})
              </p>
              <div className="flex items-center justify-between p-4 bg-white rounded-xl border border-gray-200 font-mono text-sm font-bold text-chase-navy break-all gap-2">
                <span>{selected.address}</span>
                <button
                  type="button"
                  onClick={() => copyToClipboard(selected.address)}
                  className="p-2 text-chase-blue hover:text-chase-navy hover:bg-gray-50 rounded-lg transition-colors shrink-0"
                  title="Copy Address"
                >
                  <Copy size={18} />
                </button>
              </div>
              <p className="text-xs text-amber-700 bg-amber-50 p-3 rounded-xl border border-amber-200">
                ⚠️ Send only {selected.symbol} on the {selected.network} network to this address. Then upload your payment proof below so an admin can verify and credit your balance.
              </p>
            </div>

            <form onSubmit={handleSubmit} className="space-y-6">
              <Input
                label="Transaction Hash / TxID (optional if you upload a receipt)"
                placeholder="Paste your blockchain transaction hash"
                value={txHash}
                onChange={(e) => setTxHash(e.target.value)}
              />

              <div className="space-y-2">
                <label className="block text-sm font-bold text-chase-navy uppercase tracking-wider">
                  Upload Payment Receipt / Proof of Transfer
                </label>
                <div className="relative group">
                  <input
                    type="file"
                    accept="image/*,.pdf"
                    className="absolute inset-0 opacity-0 cursor-pointer z-10"
                    onChange={(e) => {
                      if (e.target.files && e.target.files[0]) {
                        setReceiptFile(e.target.files[0]);
                      }
                    }}
                  />
                  <div className="border-2 border-dashed border-gray-300 rounded-2xl p-8 text-center group-hover:border-chase-blue transition-all bg-gray-50/50">
                    <Upload className="mx-auto text-gray-400 group-hover:text-chase-blue mb-2" size={32} />
                    <p className="text-sm font-medium text-gray-700">
                      {receiptFile ? `Selected: ${receiptFile.name}` : 'Click or drop payment receipt screenshot here'}
                    </p>
                    <p className="text-xs text-gray-400 mt-1">Supports JPG, PNG, WEBP or PDF</p>
                  </div>
                </div>
              </div>

              <div className="flex gap-4">
                <Button variant="ghost" type="button" onClick={() => setStep(1)} className="flex-1 text-gray-500">
                  Back
                </Button>
                <Button type="submit" loading={loading} className="flex-1 py-3 font-bold">
                  Submit Deposit for Approval
                </Button>
              </div>
            </form>
          </div>
        )}

        {step === 3 && (
          <div className="p-12 text-center space-y-6 animate-fade-in">
            <div className="flex justify-center">
              <CheckCircle2 size={80} className="text-green-500" />
            </div>
            <h2 className="text-2xl font-bold text-chase-navy">Crypto Deposit Submitted!</h2>
            <p className="text-gray-500 max-w-md mx-auto">
              Your {selected.symbol} deposit request of ${amount} is pending admin review. Your balance will update after approval.
            </p>
            <div className="inline-flex items-center gap-2 text-xs font-bold text-amber-700 bg-amber-50 border border-amber-200 px-4 py-2 rounded-full">
              <Clock size={14} /> Awaiting admin approval
            </div>
            <div className="pt-2">
              <Button onClick={() => window.location.href = '/dashboard'} className="w-full max-w-sm mx-auto">
                Back to Dashboard
              </Button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
};

export default Deposit;
