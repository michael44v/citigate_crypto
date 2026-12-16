import React, { useState } from 'react';
import { Bitcoin, ArrowRight, ShieldCheck, CheckCircle2, Clock, Wallet } from 'lucide-react';
import Button from '../../components/ui/Button';
import Input from '../../components/ui/Input';
import toast from 'react-hot-toast';
import api from '../../api/axios';
import { CRYPTO_ASSETS, getAsset } from '../../config/crypto';

const Withdraw = () => {
  const [asset, setAsset] = useState('BTC');
  const [amount, setAmount] = useState('');
  const [walletAddress, setWalletAddress] = useState('');
  const [loading, setLoading] = useState(false);
  const [submitted, setSubmitted] = useState(false);

  const selected = getAsset(asset);

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!amount || parseFloat(amount) <= 0) return toast.error('Enter a valid amount');
    if (!walletAddress.trim()) return toast.error('Enter your wallet address');

    setLoading(true);
    try {
      const res = await api.post('?action=crypto_withdraw', {
        asset: selected.symbol,
        network: selected.network,
        amount: parseFloat(amount),
        wallet_address: walletAddress.trim()
      });
      if (res.data.status === 'success') {
        toast.success('Crypto withdrawal request submitted');
        setSubmitted(true);
      } else {
        toast.error(res.data.message || 'Failed to submit withdrawal');
      }
    } catch (err) {
      toast.error(err.response?.data?.message || 'Failed to submit withdrawal');
    } finally {
      setLoading(false);
    }
  };

  if (submitted) {
    return (
      <div className="max-w-2xl mx-auto">
        <div className="bg-white rounded-3xl border border-chase-border shadow-xl p-12 text-center space-y-6">
          <div className="flex justify-center">
            <CheckCircle2 size={80} className="text-green-500" />
          </div>
          <h2 className="text-2xl font-bold text-chase-navy">Withdrawal Request Submitted!</h2>
          <p className="text-gray-500 max-w-md mx-auto">
            Your {selected.symbol} withdrawal of ${amount} to {walletAddress} is pending admin approval.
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
      </div>
    );
  }

  return (
    <div className="max-w-3xl mx-auto space-y-6">
      <div className="text-center mb-6">
        <h1 className="text-3xl font-bold text-chase-navy">Crypto Withdrawal</h1>
        <p className="text-gray-500">Withdraw your balance as crypto to your wallet address.</p>
      </div>

      <div className="bg-white rounded-3xl border border-chase-border shadow-xl p-8">
        <form onSubmit={handleSubmit} className="space-y-8">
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
              label="Amount to Withdraw (USD)"
              type="number"
              placeholder="0.00"
              value={amount}
              onChange={(e) => setAmount(e.target.value)}
              required
            />
            <Input
              label={`Your ${selected.symbol} Wallet Address (${selected.network})`}
              placeholder={`Enter your ${selected.symbol} wallet address`}
              value={walletAddress}
              onChange={(e) => setWalletAddress(e.target.value)}
              required
            />

            <div className="bg-chase-light/50 p-4 rounded-xl flex gap-3 items-center border border-chase-border">
              <ShieldCheck className="text-chase-blue shrink-0" size={20} />
              <p className="text-xs text-chase-navy/70 font-medium">
                The amount is held from your balance when you submit. If the admin declines the withdrawal, the funds return to your balance.
              </p>
            </div>

            <Button type="submit" loading={loading} className="w-full py-4 text-lg font-bold">
              <Wallet className="mr-2" size={20} /> Submit Withdrawal Request <ArrowRight className="ml-2" size={20} />
            </Button>
          </div>
        </form>
      </div>
    </div>
  );
};

export default Withdraw;
