import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { get, post, put, del } from '@/shared/services/api'
import { DashboardSkeleton } from '@/shared/components/Skeleton'
import { FileText, Plus, Trash2, X, Check, ChevronRight } from 'lucide-react'

// Required documents belong to one business category (required_documents.business_category_id).
interface RequiredDocument {
  id: number
  business_category_id: number
  document_name: string
  document_code: string
  description: string | null
  is_required: boolean
  has_expiration: boolean
  validity_period: string | null
  is_active: boolean
  archived_at: string | null
  sort_order: number
}

interface BusinessCategory {
  id: number
  name: string
  required_documents: RequiredDocument[]
}

const emptyDoc = { document_name: '', description: '', has_expiration: false, validity_period: '', is_required: true }

function apiMessage(err: unknown, fallback: string): string {
  const e = err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }
  const first = e.response?.data?.errors ? Object.values(e.response.data.errors)[0]?.[0] : undefined
  return first || e.response?.data?.message || fallback
}

export default function TourismOfficeCategoryDocuments() {
  const queryClient = useQueryClient()
  const [selectedCategoryId, setSelectedCategoryId] = useState<number | null>(null)
  const [showAddDocModal, setShowAddDocModal] = useState(false)
  const [newDoc, setNewDoc] = useState(emptyDoc)
  const [error, setError] = useState('')

  const { data: categories, isLoading } = useQuery({
    queryKey: ['to-category-documents'],
    // get() already unwraps the API envelope: the result is the category array.
    queryFn: () => get<BusinessCategory[]>('/tourism-office/category-documents'),
  })

  const refresh = () => queryClient.invalidateQueries({ queryKey: ['to-category-documents'] })

  const addDocMutation = useMutation({
    mutationFn: (categoryId: number) =>
      post(`/tourism-office/category-documents/${categoryId}/documents`, {
        document_name: newDoc.document_name,
        description: newDoc.description || null,
        has_expiration: newDoc.has_expiration,
        validity_period: newDoc.validity_period || null,
        is_required: newDoc.is_required,
      }),
    onSuccess: () => {
      refresh()
      setShowAddDocModal(false)
      setNewDoc(emptyDoc)
      setError('')
    },
    onError: (err) => setError(apiMessage(err, 'The document could not be added.')),
  })

  const toggleRequiredMutation = useMutation({
    mutationFn: ({ categoryId, documentId, is_required }: { categoryId: number; documentId: number; is_required: boolean }) =>
      put(`/tourism-office/category-documents/${categoryId}/documents/${documentId}`, { is_required }),
    onSuccess: refresh,
    onError: (err) => setError(apiMessage(err, 'The document could not be updated.')),
  })

  const removeDocMutation = useMutation({
    mutationFn: ({ categoryId, documentId }: { categoryId: number; documentId: number }) =>
      del(`/tourism-office/category-documents/${categoryId}/documents/${documentId}`),
    onSuccess: refresh,
    onError: (err) => setError(apiMessage(err, 'The document could not be removed.')),
  })

  const cats = Array.isArray(categories) ? categories : []
  const selectedCategory = cats.find((c) => c.id === selectedCategoryId)
  const docs = (selectedCategory?.required_documents ?? []).filter((d) => !d.archived_at)

  if (isLoading) return <DashboardSkeleton />

  return (
    <div>
      <div className="mb-8">
        <h1 className="text-2xl lg:text-3xl font-bold text-gray-100">Category Documents</h1>
        <p className="mt-1 text-sm text-gray-400">Manage required documents for each business category</p>
      </div>

      {error && (
        <div role="alert" className="mb-4 flex items-start justify-between gap-3 rounded-xl border border-red-800/50 bg-red-900/20 px-4 py-3 text-sm text-red-200">
          <span>{error}</span>
          <button onClick={() => setError('')} aria-label="Dismiss" className="text-red-300 hover:text-red-100"><X className="w-4 h-4" /></button>
        </div>
      )}

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {/* Category List */}
        <div className="lg:col-span-1">
          <div className="bg-gray-900/80 backdrop-blur-xl rounded-2xl border border-gray-700/30 shadow-lg shadow-black/5 overflow-hidden">
            <div className="px-5 py-4 border-b border-gray-800/50">
              <h2 className="text-sm font-semibold text-gray-100">Business Categories</h2>
            </div>
            <div className="divide-y divide-gray-800/50 max-h-[600px] overflow-y-auto">
              {cats.map((cat) => {
                const active = (cat.required_documents ?? []).filter((d) => !d.archived_at)
                return (
                  <button
                    key={cat.id}
                    onClick={() => setSelectedCategoryId(cat.id)}
                    className={`w-full text-left px-5 py-3.5 flex items-center justify-between transition-colors ${
                      selectedCategoryId === cat.id
                        ? 'bg-emerald-900/20 border-l-2 border-emerald-500'
                        : 'hover:bg-gray-800/30 border-l-2 border-transparent'
                    }`}
                  >
                    <div>
                      <p className={`text-sm font-medium ${selectedCategoryId === cat.id ? 'text-emerald-300' : 'text-gray-100'}`}>{cat.name}</p>
                      <p className="text-xs text-gray-500 mt-0.5">
                        {active.length} documents · {active.filter((d) => d.is_required && d.is_active).length} required
                      </p>
                    </div>
                    <ChevronRight className={`w-4 h-4 ${selectedCategoryId === cat.id ? 'text-emerald-400' : 'text-gray-600'}`} />
                  </button>
                )
              })}
            </div>
          </div>
        </div>

        {/* Document List */}
        <div className="lg:col-span-2">
          {!selectedCategoryId ? (
            <div className="bg-gray-900/80 backdrop-blur-xl rounded-2xl border border-gray-700/30 p-12 text-center">
              <FileText className="w-12 h-12 text-gray-600 mx-auto mb-4" />
              <p className="text-gray-400">Select a category to view its required documents.</p>
            </div>
          ) : (
            <div className="bg-gray-900/80 backdrop-blur-xl rounded-2xl border border-gray-700/30 shadow-lg shadow-black/5 overflow-hidden">
              <div className="px-6 py-4 border-b border-gray-800/50 flex items-center justify-between">
                <div>
                  <h2 className="text-lg font-semibold text-gray-100">{selectedCategory?.name}</h2>
                  <p className="text-xs text-gray-500 mt-0.5">{docs.length} documents</p>
                </div>
                <button
                  onClick={() => setShowAddDocModal(true)}
                  className="inline-flex items-center gap-2 bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-2 rounded-xl text-xs font-medium transition"
                >
                  <Plus className="w-3.5 h-3.5" /> Add Document
                </button>
              </div>

              {!docs.length ? (
                <div className="p-12 text-center">
                  <p className="text-gray-500">No documents assigned to this category yet.</p>
                </div>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b border-gray-800/50 bg-gray-800/30">
                        <th className="text-left px-5 py-3 text-xs font-semibold uppercase tracking-wider text-gray-400">Document</th>
                        <th className="text-left px-5 py-3 text-xs font-semibold uppercase tracking-wider text-gray-400">Expires</th>
                        <th className="text-center px-5 py-3 text-xs font-semibold uppercase tracking-wider text-gray-400">Required</th>
                        <th className="text-right px-5 py-3 text-xs font-semibold uppercase tracking-wider text-gray-400">Action</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-800/50">
                      {docs.map((doc) => (
                        <tr key={doc.id} className="hover:bg-gray-800/30 transition-colors">
                          <td className="px-5 py-3">
                            <p className="font-medium text-gray-100">{doc.document_name}</p>
                            {doc.description && <p className="text-xs text-gray-500 mt-0.5 max-w-[300px] truncate">{doc.description}</p>}
                            {!doc.is_active && <p className="text-xs text-amber-400 mt-0.5">Inactive</p>}
                          </td>
                          <td className="px-5 py-3">
                            {doc.has_expiration ? (
                              <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-900/20 text-amber-300 border border-amber-800/50">
                                {doc.validity_period || 'Yes'}
                              </span>
                            ) : (
                              <span className="text-gray-600 text-xs">No</span>
                            )}
                          </td>
                          <td className="px-5 py-3 text-center">
                            <button
                              aria-label={doc.is_required ? 'Make optional' : 'Make required'}
                              onClick={() => toggleRequiredMutation.mutate({
                                categoryId: selectedCategoryId,
                                documentId: doc.id,
                                is_required: !doc.is_required,
                              })}
                              className={`inline-flex items-center justify-center w-7 h-7 rounded-lg transition ${
                                doc.is_required
                                  ? 'bg-emerald-600 text-white'
                                  : 'bg-gray-800 text-gray-500 hover:bg-gray-700'
                              }`}
                            >
                              <Check className="w-4 h-4" />
                            </button>
                          </td>
                          <td className="px-5 py-3 text-right">
                            <button
                              aria-label="Remove document"
                              onClick={() => {
                                if (confirm(`Remove "${doc.document_name}" from this category?`)) {
                                  removeDocMutation.mutate({ categoryId: selectedCategoryId, documentId: doc.id })
                                }
                              }}
                              className="p-1.5 text-gray-400 hover:text-red-400 hover:bg-gray-800 rounded-lg transition"
                            >
                              <Trash2 className="w-4 h-4" />
                            </button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          )}
        </div>
      </div>

      {/* Add Document Modal */}
      {showAddDocModal && selectedCategoryId && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
          <div className="bg-gray-900 border border-gray-700/50 rounded-2xl w-full max-w-md max-h-[90vh] overflow-y-auto shadow-2xl">
            <div className="flex items-center justify-between px-6 py-4 border-b border-gray-800/50">
              <h2 className="text-lg font-semibold text-gray-100">Add Document to {selectedCategory?.name}</h2>
              <button onClick={() => setShowAddDocModal(false)} aria-label="Close" className="text-gray-400 hover:text-gray-200"><X className="w-5 h-5" /></button>
            </div>
            <div className="p-6 space-y-4">
              <div>
                <label htmlFor="doc-name" className="block text-xs font-medium text-gray-400 mb-1.5">Name *</label>
                <input id="doc-name" type="text" value={newDoc.document_name} onChange={(e) => setNewDoc({ ...newDoc, document_name: e.target.value })} className="w-full bg-gray-800/60 border border-gray-700/50 rounded-xl px-3 py-2 text-sm text-gray-100 focus:outline-none focus:border-emerald-600/50" placeholder="e.g. Sanitary Permit" />
              </div>
              <div>
                <label htmlFor="doc-description" className="block text-xs font-medium text-gray-400 mb-1.5">Description</label>
                <textarea id="doc-description" value={newDoc.description} onChange={(e) => setNewDoc({ ...newDoc, description: e.target.value })} rows={2} className="w-full bg-gray-800/60 border border-gray-700/50 rounded-xl px-3 py-2 text-sm text-gray-100 focus:outline-none focus:border-emerald-600/50" />
              </div>
              <div className="flex items-center gap-6">
                <label className="flex items-center gap-2 cursor-pointer">
                  <input type="checkbox" checked={newDoc.is_required} onChange={(e) => setNewDoc({ ...newDoc, is_required: e.target.checked })} className="w-4 h-4 rounded bg-gray-800 border-gray-600 text-emerald-500 focus:ring-emerald-500" />
                  <span className="text-xs text-gray-400">Required</span>
                </label>
                <label className="flex items-center gap-2 cursor-pointer">
                  <input type="checkbox" checked={newDoc.has_expiration} onChange={(e) => setNewDoc({ ...newDoc, has_expiration: e.target.checked })} className="w-4 h-4 rounded bg-gray-800 border-gray-600 text-emerald-500 focus:ring-emerald-500" />
                  <span className="text-xs text-gray-400">Has expiration</span>
                </label>
              </div>
              {newDoc.has_expiration && (
                <div>
                  <label htmlFor="doc-validity" className="block text-xs font-medium text-gray-400 mb-1.5">Validity period</label>
                  <input id="doc-validity" type="text" value={newDoc.validity_period} onChange={(e) => setNewDoc({ ...newDoc, validity_period: e.target.value })} className="w-full bg-gray-800/60 border border-gray-700/50 rounded-xl px-3 py-2 text-sm text-gray-100 focus:outline-none focus:border-emerald-600/50" placeholder="e.g. 1 Year" />
                </div>
              )}
            </div>
            <div className="flex items-center justify-end gap-3 px-6 py-4 border-t border-gray-800/50">
              <button onClick={() => setShowAddDocModal(false)} className="px-4 py-2 text-sm text-gray-400 hover:text-gray-200 transition">Cancel</button>
              <button
                onClick={() => addDocMutation.mutate(selectedCategoryId)}
                disabled={!newDoc.document_name.trim() || addDocMutation.isPending}
                className="px-5 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white rounded-xl text-sm font-medium transition"
              >
                {addDocMutation.isPending ? 'Adding...' : 'Add'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
