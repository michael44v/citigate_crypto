import React, { useState, useEffect } from 'react';
import api from '../../api/axios';
import { formatUSD } from '../../utils/formatCurrency';
import { Check, X, RefreshCw, Clock, ArrowLeftRight } from 'lucide-react';
import toast from 'react-hot-toast';

const TransferApproval = () => {
  const [transfers, setTransfers] = useState([]);
  const [loading, setLoading] = useState(true);
  const [processingId, setProcessingId] = useState(null);

  const fetchPending = async () => {
    setLoading(true);
    try {
      const res = await api.get('?action=admin_get_pending_transfers');
      if (res.data.status === 'success') {
        setTransfers(res.data.data || []);
      } else {
        setTransfers([]);
      }
    } catch (err) {
      console.error('Failed to fetch pending transfers', err);
      toast.error('Failed to load pending transfers');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchPending();
  }, []);

  const handleApprove = async (txId) => {
    setProcessingId(txId);
    try {
      const res = await api.post('?action=admin_approve_transfer', { transaction_id: txId });
      if (res.data.status === 'success') {
        toast.success('Transfer approved');
        fetchPending();
      } else {
        toast.error(res.data.message || 'Failed to approve transfer');
      }
    } catch (err) {
      toast.error('Error approving transfer');
    } finally {
      setProcessingId(null);
    }
  };

  const handleDecline = async (txId) => {
    const reason = window.prompt('Enter reason for declining transfer (optional):', 'Could not verify transfer');
    if (reason === null) return;

    setProcessingId(txId);
    try {
      const res = await api.post('?action=admin_reject_transfer', { transaction_id: txId, reason });
      if (res.data.status === 'success') {
        toast.success('Transfer declined and funds refunded');
        fetchPending();
      } else {
        toast.error(res.data.message || 'Failed to decline transfer');
      }
    } catch (err) {
      toast.error('Error declining transfer');
    } finally {
      setProcessingId(null);
    }
  };

  return (
    <div className="space-y-6">
      <div className="flex justify-between items-center">
        <div>
          <h1 className="text-2xl font-bold text-chase-navy">Transfer Approvals</h1>
          <p className="text-xs text-gray-500">Review, approve or decline pending user transfers.</p>
        </div>
        <button
          onClick={fetchPending}
          className="flex items-center gap-2 px-3 py-2 bg-gray-100 hover:bg-gray-200 text-chase-navy rounded-lg text-xs font-bold transition-colors"
        >
          <RefreshCw size={14} className={loading ? 'animate-spin' : ''} /> Refresh
        </button>
      </div>

      <div className="bg-white rounded-2xl border border-chase-border overflow-hidden shadow-sm">
        {loading ? (
          <div className="p-12 text-center text-gray-500 font-medium">Loading pending transfers...</div>
        ) : transfers.length === 0 ? (
          <div className="p-12 text-center space-y-3">
            <div className="w-12 h-12 bg-green-50 text-green-600 rounded-full flex items-center justify-center mx-auto">
              <Clock size={24} />
            </div>
            <h3 className="font-bold text-chase-navy">No Pending Transfers</h3>
            <p className="text-xs text-gray-500 max-w-sm mx-auto">All transfers have been processed.</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left border-collapse">
              <thead>
                <tr className="bg-gray-50 border-b border-chase-border text-[11px] font-bold text-gray-500 uppercase tracking-wider">
                  <th className="p-4">From</th>
                  <th className="p-4">To</th>
                  <th className="p-4">Amount</th>
                  <th className="p-4">Details</th>
                  <th className="p-4">Date</th>
                  <th className="p-4 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-chase-border text-xs">
                {transfers.map((item) => (
                  <tr key={item.transaction_id} className="hover:bg-gray-50/50 transition-colors">
                    <td className="p-4">
                      <div>
                        <p className="font-bold text-chase-navy">{item.full_name}</p>
                        <p className="text-[11px] text-gray-500">{item.account_number}</p>
                      </div>
                    </td>
                    <td className="p-4">
                      <div>
                        <p className="font-bold text-chase-navy">{item.counterparty_name || 'Unknown'}</p>
                        <p className="text-[11px] text-gray-500">{item.counterparty_account || ''}</p>
                      </div>
                    </td>
                    <td className="p-4">
                      <span className="font-black text-red-600 text-sm">
                        -{formatUSD(item.amount)}
                      </span>
                    </td>
                    <td className="p-4 max-w-xs">
                      <p className="font-medium text-chase-navy break-words">{item.narration}</p>
                      <p className="text-[10px] text-gray-400 font-mono mt-0.5">Ref: {item.reference}</p>
                    </td>
                    <td className="p-4 text-gray-500 text-[11px]">
                      {new Date(item.created_at).toLocaleString()}
                    </td>
                    <td className="p-4 text-right">
                      <div className="flex justify-end gap-2">
                        <button
                          onClick={() => handleApprove(item.transaction_id)}
                          disabled={processingId === item.transaction_id}
                          className="flex items-center gap-1 px-3 py-1.5 bg-green-600 hover:bg-green-700 text-white rounded-lg font-bold text-xs shadow-sm transition-colors disabled:opacity-50"
                        >
                          <Check size={14} /> Approve
                        </button>
                        <button
                          onClick={() => handleDecline(item.transaction_id)}
                          disabled={processingId === item.transaction_id}
                          className="flex items-center gap-1 px-3 py-1.5 bg-red-100 hover:bg-red-200 text-red-700 rounded-lg font-bold text-xs transition-colors disabled:opacity-50"
                        >
                          <X size={14} /> Decline
                        </button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
};

export default TransferApproval;
