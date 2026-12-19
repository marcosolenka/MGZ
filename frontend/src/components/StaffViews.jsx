import React, { useEffect, useState, useCallback, useRef } from 'react';
import TerminalActivationView from './TerminalActivationView.jsx';
import { playAlertSound, unlockAudio } from '../utils/alertSound.js';

const formatBRL = (v) =>
  new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(v || 0));

const formatTime = (iso) => {
  if (!iso) return '—';
  return new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
};

// ==================== LOGIN ====================
export function LoginView({ user, branding, onLoginSuccess, onNavigate }) {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  const handleSubmit = async (e) => {
    e.preventDefault();
    setLoading(true);
    setError('');
    try {
      const res = await fetch('/api/auth/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ user: username, password }),
      });
      const data = await res.json();
      if (!res.ok) {
        setError(data.error || 'Falha na autenticação.');
        return;
      }
      onLoginSuccess(data.user);
      if (data.user.role === 'root') onNavigate('/root');
      else if (data.user.role === 'admin') onNavigate('/admin');
      else onNavigate('/caixa');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="auth-page">
      <div className="auth-card">
        <img
          src={branding?.logoUrl || '/assets/images/logo-mgz.svg'}
          alt={branding?.establishmentName || 'MGZ'}
          className="auth-logo"
        />
        <h1>Área Restrita — {branding?.establishmentName || 'MGZ'}</h1>
        <p className="auth-sub">Informe seu usuário e senha para acessar o sistema</p>

        {user ? (
          <div className="auth-logged-box">
            <p>
              Conectado como <strong>{user.name}</strong> ({user.role})
            </p>
            <div className="auth-links">
              <button className="btn-primary" onClick={() => onNavigate('/caixa')}>
                Ir para Caixa
              </button>
              {(user.role === 'admin' || user.role === 'root') && (
                <>
                  <button className="btn-primary" onClick={() => onNavigate('/admin')}>
                    Ir para Dashboards
                  </button>
                  <button className="btn-primary" onClick={() => onNavigate('/admin/produtos')}>
                    Gerenciar Produtos
                  </button>
                  <button className="btn-primary" onClick={() => onNavigate('/admin/categorias')}>
                    Gerenciar Categorias
                  </button>
                  <button className="btn-primary" onClick={() => onNavigate('/admin/sabores')}>
                    Gerenciar Sabores e Adicionais
                  </button>
                  <button className="btn-primary" onClick={() => onNavigate('/admin/usuarios')}>
                    Gerenciar Usuários
                  </button>
                </>
              )}
              {user.role === 'root' && (
                <button className="btn-primary" onClick={() => onNavigate('/root')}>
                  Ir para Painel Root
                </button>
              )}
            </div>
          </div>
        ) : (
          <form onSubmit={handleSubmit} className="auth-form">
            <label>
              Usuário
              <input
                type="text"
                value={username}
                onChange={(e) => setUsername(e.target.value)}
                placeholder="ex.: admin, caixa1 ou root"
                required
              />
            </label>
            <label>
              Senha
              <input
                type="password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="Digite sua senha"
                required
              />
            </label>
            {error && <div className="form-error">{error}</div>}
            <button type="submit" className="btn-primary large" disabled={loading}>
              {loading ? 'Entrando...' : 'Entrar'}
            </button>
          </form>
        )}

        <div className="auth-footer-links">
          <button className="btn-ghost" onClick={() => onNavigate('/')}>
            ← Voltar ao Totem
          </button>
        </div>
      </div>
    </div>
  );
}

// ==================== BARRA SUPERIOR DA ÁREA INTERNA ====================
function StaffNav({ user, branding, currentPath, onNavigate, onLogout, onUserUpdated }) {
  const [profileOpen, setProfileOpen] = useState(false);
  const [profileForm, setProfileForm] = useState({
    name: user?.name || '',
    newPassword: '',
    confirmPassword: '',
  });
  const [profileSaving, setProfileSaving] = useState(false);
  const [profileMsg, setProfileMsg] = useState({ type: '', text: '' });

  const openProfile = () => {
    setProfileForm({
      name: user?.name || '',
      newPassword: '',
      confirmPassword: '',
    });
    setProfileMsg({ type: '', text: '' });
    setProfileOpen(true);
  };

  const handleSaveProfile = async (e) => {
    e.preventDefault();
    setProfileMsg({ type: '', text: '' });

    const trimmedName = profileForm.name.trim();
    if (!trimmedName) {
      setProfileMsg({ type: 'error', text: 'Informe seu nome completo.' });
      return;
    }

    if (profileForm.newPassword || profileForm.confirmPassword) {
      if (profileForm.newPassword.length < 6) {
        setProfileMsg({ type: 'error', text: 'A nova senha deve possuir pelo menos 6 caracteres.' });
        return;
      }
      if (profileForm.newPassword !== profileForm.confirmPassword) {
        setProfileMsg({ type: 'error', text: 'As duas senhas digitadas não conferem.' });
        return;
      }
    }

    setProfileSaving(true);
    try {
      const res = await fetch('/api/auth/profile', {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          name: trimmedName,
          newPassword: profileForm.newPassword,
          confirmPassword: profileForm.confirmPassword,
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        setProfileMsg({ type: 'error', text: data.error || 'Não foi possível atualizar seu perfil.' });
        return;
      }
      if (onUserUpdated && data.user) {
        onUserUpdated(data.user);
      }
      setProfileForm((prev) => ({
        ...prev,
        name: data.user?.name || trimmedName,
        newPassword: '',
        confirmPassword: '',
      }));
      setProfileMsg({ type: 'success', text: 'Perfil atualizado com sucesso!' });
    } finally {
      setProfileSaving(false);
    }
  };

  const roleText =
    user?.role === 'root' ? 'Root' : user?.role === 'admin' ? 'Administrador' : 'Caixa';

  return (
    <>
      <header className="staff-header">
        <div className="staff-brand">
          <img
            src={branding?.logoUrl || '/assets/images/logo-mgz.svg'}
            alt={branding?.establishmentName || 'MGZ'}
          />
          <div>
            <strong>{branding?.establishmentName || 'MGZ Gestão'}</strong>
            <span>
              {user?.name} • Perfil: <b>{roleText}</b>
            </span>
          </div>
        </div>

        <nav className="staff-nav">
          <button className={currentPath === '/caixa' ? 'active' : ''} onClick={() => onNavigate('/caixa')}>
            Caixa
          </button>
          {(user?.role === 'admin' || user?.role === 'root') && (
            <>
              <button className={currentPath === '/admin' ? 'active' : ''} onClick={() => onNavigate('/admin')}>
                Dashboards
              </button>
              <button
                className={currentPath.startsWith('/admin/produtos') ? 'active' : ''}
                onClick={() => onNavigate('/admin/produtos')}
              >
                Produtos
              </button>
              <button
                className={currentPath.startsWith('/admin/categorias') ? 'active' : ''}
                onClick={() => onNavigate('/admin/categorias')}
              >
                Categorias
              </button>
              <button
                className={
                  currentPath.startsWith('/admin/sabores') || currentPath.startsWith('/admin/extras')
                    ? 'active'
                    : ''
                }
                onClick={() => onNavigate('/admin/sabores')}
              >
                Sabores &amp; Extras
              </button>
              <button
                className={currentPath.startsWith('/admin/usuarios') ? 'active' : ''}
                onClick={() => onNavigate('/admin/usuarios')}
              >
                Usuários
              </button>
            </>
          )}
          {user?.role === 'root' && (
            <button className={currentPath === '/root' ? 'active' : ''} onClick={() => onNavigate('/root')}>
              Módulo Root
            </button>
          )}
          <button
            type="button"
            className="btn-profile-icon"
            title="Meu Perfil"
            aria-label="Meu Perfil"
            onClick={openProfile}
          >
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
              <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" />
              <circle cx="12" cy="7" r="4" />
            </svg>
          </button>
          <button className="btn-logout" onClick={onLogout}>
            Sair
          </button>
        </nav>
      </header>

      {profileOpen && (
        <div className="modal-backdrop" onClick={() => !profileSaving && setProfileOpen(false)}>
          <div className="modal-box profile-modal-box" onClick={(e) => e.stopPropagation()}>
            <button
              className="modal-close"
              disabled={profileSaving}
              onClick={() => setProfileOpen(false)}
            >
              ✕
            </button>
            <h3>Meu Perfil</h3>
            <p className="profile-meta-line">
              Login: <strong>@{user?.user}</strong> • Perfil:{' '}
              <span className={`role-pill role-${user?.role}`}>{roleText}</span>
            </p>

            <form onSubmit={handleSaveProfile} className="auth-form">
              <label>
                Nome Completo *
                <input
                  type="text"
                  required
                  value={profileForm.name}
                  onChange={(e) => setProfileForm({ ...profileForm, name: e.target.value })}
                  placeholder="Digite seu nome completo"
                />
              </label>

              <label>
                Nova Senha (opcional — mínimo 6 caracteres)
                <input
                  type="password"
                  value={profileForm.newPassword}
                  onChange={(e) => setProfileForm({ ...profileForm, newPassword: e.target.value })}
                  placeholder="Deixe em branco para manter a senha atual"
                />
              </label>

              <label>
                Confirmar Nova Senha
                <input
                  type="password"
                  required={profileForm.newPassword.length > 0}
                  value={profileForm.confirmPassword}
                  onChange={(e) => setProfileForm({ ...profileForm, confirmPassword: e.target.value })}
                  placeholder="Digite a nova senha novamente"
                />
              </label>

              {profileMsg.text && (
                <div className={profileMsg.type === 'error' ? 'form-error' : 'form-success'}>
                  {profileMsg.text}
                </div>
              )}

              <div className="step-actions">
                <button
                  type="button"
                  className="btn-ghost"
                  disabled={profileSaving}
                  onClick={() => setProfileOpen(false)}
                >
                  Fechar
                </button>
                <button type="submit" className="btn-primary" disabled={profileSaving}>
                  {profileSaving ? 'Salvando...' : 'Salvar Alterações'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </>
  );
}

// ==================== DASHBOARDS (SOMENTE DASHBOARDS, PROTEGIDO) ====================
const toIsoDate = (dateObj) => {
  const y = dateObj.getFullYear();
  const m = String(dateObj.getMonth() + 1).padStart(2, '0');
  const d = String(dateObj.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
};

export function AdminDashboardView({ user, branding, onUserUpdated, onNavigate, onLogout }) {
  const [dashboard, setDashboard] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const [periodPreset, setPeriodPreset] = useState('all'); // today | 7d | 30d | 60d | all | custom
  const [filters, setFilters] = useState({
    startDate: '',
    endDate: '',
    categoryId: '',
    productId: '',
    paymentMethod: '',
    status: '',
  });

  const loadData = useCallback(async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams();
      if (filters.startDate) params.set('startDate', filters.startDate);
      if (filters.endDate) params.set('endDate', filters.endDate);
      if (filters.categoryId) params.set('categoryId', filters.categoryId);
      if (filters.productId) params.set('productId', filters.productId);
      if (filters.paymentMethod) params.set('paymentMethod', filters.paymentMethod);
      if (filters.status) params.set('status', filters.status);

      const qs = params.toString();
      const dRes = await fetch(qs ? `/api/dashboard?${qs}` : '/api/dashboard');
      if (dRes.status === 401) {
        onNavigate('/login');
        return;
      }
      if (dRes.status === 403) {
        setError('Acesso restrito aos perfis Administrador ou Root.');
        return;
      }
      setDashboard(await dRes.json());
    } finally {
      setLoading(false);
    }
  }, [filters, onNavigate]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const applyPeriodPreset = (preset) => {
    setPeriodPreset(preset);
    if (preset === 'all') {
      setFilters((prev) => ({ ...prev, startDate: '', endDate: '' }));
      return;
    }
    const end = new Date();
    const start = new Date();
    if (preset === '7d') start.setDate(end.getDate() - 6);
    if (preset === '30d') start.setDate(end.getDate() - 29);
    if (preset === '60d') start.setDate(end.getDate() - 59);
    setFilters((prev) => ({
      ...prev,
      startDate: toIsoDate(start),
      endDate: toIsoDate(end),
    }));
  };

  const clearFilters = () => {
    setPeriodPreset('all');
    setFilters({
      startDate: '',
      endDate: '',
      categoryId: '',
      productId: '',
      paymentMethod: '',
      status: '',
    });
  };

  if (error) {
    return (
      <div className="staff-shell">
        <StaffNav user={user} branding={branding} currentPath="/admin" onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
        <div className="staff-main">
          <div className="form-error">{error}</div>
        </div>
      </div>
    );
  }

  const filterOptions = dashboard?.filterOptions || {
    categories: [],
    products: [],
    paymentMethods: ['PIX', 'Cartão de Crédito', 'Cartão de Débito', 'Dinheiro'],
    statuses: ['Entregue', 'Em Preparo', 'Pronto', 'Pendente', 'Cancelado'],
  };

  const productsForSelect = filters.categoryId
    ? filterOptions.products.filter((p) => p.categoryId === filters.categoryId)
    : filterOptions.products;

  const hasActiveFilters = Boolean(
    filters.startDate ||
      filters.endDate ||
      filters.categoryId ||
      filters.productId ||
      filters.paymentMethod ||
      filters.status
  );

  // Alterna automaticamente entre série diária (<= 31 dias) e mensal (> 31 dias)
  const dailySeries = dashboard?.dailyRevenue || [];
  const monthlySeries = dashboard?.monthlyRevenue || [];
  const useDailyChart = dailySeries.length > 0 && dailySeries.length <= 31 && (filters.startDate || filters.endDate);
  const chartSeries = useDailyChart ? dailySeries : monthlySeries;
  const maxRev = Math.max(...chartSeries.map((m) => Number(m.revenue || 0)), 1);

  const categorySeries = dashboard?.byCategory || [];
  const maxCatRev = Math.max(...categorySeries.map((c) => Number(c.revenue || 0)), 1);
  const catColors = ['#e11d48', '#7c3aed', '#0284c7', '#16a34a', '#f59e0b'];

  const buildExportUrl = (section, format) => {
    const params = new URLSearchParams();
    params.set('section', section);
    params.set('format', format);
    if (filters.startDate) params.set('startDate', filters.startDate);
    if (filters.endDate) params.set('endDate', filters.endDate);
    if (filters.categoryId) params.set('categoryId', filters.categoryId);
    if (filters.productId) params.set('productId', filters.productId);
    if (filters.paymentMethod) params.set('paymentMethod', filters.paymentMethod);
    if (filters.status) params.set('status', filters.status);
    return `/api/dashboard/export?${params.toString()}`;
  };

  const renderCardExports = (section) => (
    <div className="card-export-actions">
      <a className="btn-export csv" href={buildExportUrl(section, 'csv')} download>
        CSV
      </a>
      <a className="btn-export pdf" href={buildExportUrl(section, 'pdf')} download>
        PDF
      </a>
    </div>
  );

  return (
    <div className="staff-shell">
      <StaffNav user={user} branding={branding} currentPath="/admin" onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
      <main className="staff-main">
        <div className="staff-page-head">
          <h2>Dashboards Comerciais</h2>
          <div className="dash-head-actions">
            <a className="btn-export-main csv" href={buildExportUrl('all', 'csv')} download>
              Exportar Completo (CSV)
            </a>
            <a className="btn-export-main pdf" href={buildExportUrl('all', 'pdf')} download>
              Exportar Completo (PDF)
            </a>
          </div>
        </div>

        {/* Barra de Filtros */}
        <section className="staff-card filter-panel">
          <div className="filter-presets">
            <span className="filter-group-label">Período:</span>
            {[
              { id: 'today', label: 'Hoje' },
              { id: '7d', label: '7 dias' },
              { id: '30d', label: '30 dias' },
              { id: '60d', label: '60 dias' },
              { id: 'all', label: 'Todo o período' },
            ].map((p) => (
              <button
                key={p.id}
                type="button"
                className={`filter-chip ${periodPreset === p.id ? 'active' : ''}`}
                onClick={() => applyPeriodPreset(p.id)}
              >
                {p.label}
              </button>
            ))}
            {hasActiveFilters && (
              <button type="button" className="btn-danger-outline filter-clear-btn" onClick={clearFilters}>
                Limpar filtros
              </button>
            )}
          </div>

          <div className="filter-controls-grid">
            <label>
              Data inicial
              <input
                type="date"
                value={filters.startDate}
                onChange={(e) => {
                  setPeriodPreset('custom');
                  setFilters((prev) => ({ ...prev, startDate: e.target.value }));
                }}
              />
            </label>

            <label>
              Data final
              <input
                type="date"
                value={filters.endDate}
                onChange={(e) => {
                  setPeriodPreset('custom');
                  setFilters((prev) => ({ ...prev, endDate: e.target.value }));
                }}
              />
            </label>

            <label>
              Categoria
              <select
                value={filters.categoryId}
                onChange={(e) =>
                  setFilters((prev) => ({
                    ...prev,
                    categoryId: e.target.value,
                    productId: '',
                  }))
                }
              >
                <option value="">Todas as categorias</option>
                {filterOptions.categories.map((c) => (
                  <option key={c._id} value={c._id}>
                    {c.name}
                  </option>
                ))}
              </select>
            </label>

            <label>
              Produto
              <select
                value={filters.productId}
                onChange={(e) => setFilters((prev) => ({ ...prev, productId: e.target.value }))}
              >
                <option value="">Todos os produtos</option>
                {productsForSelect.map((p) => (
                  <option key={p._id} value={p._id}>
                    {p.name}
                  </option>
                ))}
              </select>
            </label>

            <label>
              Pagamento
              <select
                value={filters.paymentMethod}
                onChange={(e) => setFilters((prev) => ({ ...prev, paymentMethod: e.target.value }))}
              >
                <option value="">Todas as formas</option>
                {filterOptions.paymentMethods.map((m) => (
                  <option key={m} value={m}>
                    {m}
                  </option>
                ))}
              </select>
            </label>

            <label>
              Status do Pedido
              <select
                value={filters.status}
                onChange={(e) => setFilters((prev) => ({ ...prev, status: e.target.value }))}
              >
                <option value="">Todos os status</option>
                {filterOptions.statuses.map((s) => (
                  <option key={s} value={s}>
                    {s}
                  </option>
                ))}
              </select>
            </label>
          </div>
        </section>

        <div className="kpi-grid">
          <div className="kpi-card">
            <span>Pedidos Encontrados</span>
            <strong>{loading ? '...' : dashboard?.summary?.totalOrders ?? 0}</strong>
          </div>
          <div className="kpi-card">
            <span>Faturamento (Pedidos Pagos)</span>
            <strong>{loading ? '...' : formatBRL(dashboard?.summary?.grossRevenue)}</strong>
          </div>
          <div className="kpi-card">
            <span>Ticket Médio</span>
            <strong>{loading ? '...' : formatBRL(dashboard?.summary?.averageTicket)}</strong>
          </div>
          <div className="kpi-card">
            <span>Itens Vendidos</span>
            <strong>{loading ? '...' : dashboard?.summary?.totalItemsSold ?? 0}</strong>
          </div>
        </div>

        <div className="staff-two-col">
          <div className="staff-card">
            <div className="card-header-row">
              <h3>{useDailyChart ? 'Faturamento Diário' : 'Faturamento Mensal'}</h3>
              {renderCardExports('revenue')}
            </div>
            {chartSeries.length === 0 ? (
              <p className="hint-text">Nenhum pedido pago encontrado para os filtros selecionados.</p>
            ) : (
              <div className="bar-chart">
                {chartSeries.map((m) => (
                  <div key={m._id} className="bar-row">
                    <span className="bar-label">
                      {useDailyChart ? m._id.slice(5).split('-').reverse().join('/') : m._id}
                    </span>
                    <div className="bar-track">
                      <div
                        className="bar-fill"
                        style={{ width: `${Math.round((Number(m.revenue) / maxRev) * 100)}%` }}
                      />
                    </div>
                    <span className="bar-val">
                      {formatBRL(m.revenue)} ({m.orders})
                    </span>
                  </div>
                ))}
              </div>
            )}
          </div>

          <div className="staff-card">
            <div className="card-header-row">
              <h3>Faturamento por Categoria</h3>
              {renderCardExports('categories')}
            </div>
            {categorySeries.length === 0 ? (
              <p className="hint-text">Nenhuma venda por categoria encontrada para os filtros selecionados.</p>
            ) : (
              <div className="cat-chart">
                {categorySeries.map((cat, idx) => (
                  <div key={cat.categoryId} className="cat-bar-item">
                    <div className="cat-bar-header">
                      <strong>{cat.name}</strong>
                      <span>
                        {formatBRL(cat.revenue)} • {cat.percentage}% ({cat.quantity} itens)
                      </span>
                    </div>
                    <div className="bar-track">
                      <div
                        className="bar-fill"
                        style={{
                          width: `${Math.round((Number(cat.revenue) / maxCatRev) * 100)}%`,
                          background: catColors[idx % catColors.length],
                        }}
                      />
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>

        <div className="staff-two-col">
          <div className="staff-card">
            <div className="card-header-row">
              <h3>Pagamentos Efetuados por Método</h3>
              {renderCardExports('payments')}
            </div>
            {(dashboard?.byPaymentMethod || []).length === 0 ? (
              <p className="hint-text">Sem pagamentos efetuados no filtro atual.</p>
            ) : (
              <table>
                <thead>
                  <tr>
                    <th>Método</th>
                    <th>Qtd.</th>
                    <th>Valor</th>
                  </tr>
                </thead>
                <tbody>
                  {(dashboard?.byPaymentMethod || []).map((p) => (
                    <tr key={p._id}>
                      <td>{p._id}</td>
                      <td>{p.count}</td>
                      <td>{formatBRL(p.amount)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>

          <div className="staff-card">
            <div className="card-header-row">
              <h3>Pedidos por Status</h3>
              {renderCardExports('status')}
            </div>
            {(dashboard?.byStatus || []).length === 0 ? (
              <p className="hint-text">Nenhum pedido encontrado para os filtros selecionados.</p>
            ) : (
              <table>
                <thead>
                  <tr>
                    <th>Status</th>
                    <th>Quantidade</th>
                    <th>Volume Total</th>
                  </tr>
                </thead>
                <tbody>
                  {(dashboard?.byStatus || []).map((s) => (
                    <tr key={s._id}>
                      <td>{s._id}</td>
                      <td>{s.count}</td>
                      <td>{formatBRL(s.total)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        </div>

        <div className="staff-card mb-16">
          <div className="card-header-row">
            <h3>Desempenho de Produtos (Mais Vendidos)</h3>
            {renderCardExports('products')}
          </div>
          {(dashboard?.topProducts || []).length === 0 ? (
            <p className="hint-text">Nenhum item vendido encontrado para os filtros selecionados.</p>
          ) : (
            <table>
              <thead>
                <tr>
                  <th>Produto</th>
                  <th>Qtd.</th>
                  <th>Receita</th>
                </tr>
              </thead>
              <tbody>
                {(dashboard?.topProducts || []).map((p) => (
                  <tr key={p._id}>
                    <td>{p._id}</td>
                    <td>{p.quantity}</td>
                    <td>{formatBRL(p.revenue)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>

        <div className="staff-card">
          <div className="card-header-row">
            <div>
              <h3>Histórico de Pedidos</h3>
              <span className="hint-text">
                Exibindo os últimos {(dashboard?.ordersHistory || []).length} pedidos do filtro (a exportação inclui o histórico completo do período).
              </span>
            </div>
            {renderCardExports('orders')}
          </div>
          {(dashboard?.ordersHistory || []).length === 0 ? (
            <p className="hint-text">Nenhum pedido encontrado para os filtros selecionados.</p>
          ) : (
            <div className="table-scroll">
              <table>
                <thead>
                  <tr>
                    <th>Data/Hora</th>
                    <th>Senha</th>
                    <th>Status</th>
                    <th>Pagamento</th>
                    <th>Itens</th>
                    <th>Total</th>
                  </tr>
                </thead>
                <tbody>
                  {(dashboard?.ordersHistory || []).map((o) => (
                    <tr key={o._id}>
                      <td>
                        {o.createdAt
                          ? new Date(o.createdAt).toLocaleString('pt-BR', {
                              day: '2-digit',
                              month: '2-digit',
                              year: 'numeric',
                              hour: '2-digit',
                              minute: '2-digit',
                            })
                          : o.dailySequenceDate}
                      </td>
                      <td>
                        <strong>#{String(o.requestNumber).padStart(3, '0')}</strong>
                      </td>
                      <td>{o.status}</td>
                      <td>{o.paymentMethod}</td>
                      <td>{o.itemsSummary}</td>
                      <td>
                        <strong>{formatBRL(o.total)}</strong>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </main>
    </div>
  );
}

// ==================== PRODUTOS — CADASTRO E ALTERAÇÕES (PROTEGIDO) ====================
export function AdminProductsView({ user, branding, initialView = 'active', onUserUpdated, onNavigate, onLogout }) {
  const isInactiveView = initialView === 'inactive';
  const currentRoute = isInactiveView ? '/admin/produtos/inativos' : '/admin/produtos';
  const [products, setProducts] = useState([]);
  const [categories, setCategories] = useState([]);
  const [flavors, setFlavors] = useState([]);
  const [extras, setExtras] = useState([]);
  const [availableImages, setAvailableImages] = useState([]);
  const [maxImageSizeKb, setMaxImageSizeKb] = useState(2048);
  const [maxImageSizeLabel, setMaxImageSizeLabel] = useState('2 MB');
  const [uploadingImage, setUploadingImage] = useState(false);
  const [uploadError, setUploadError] = useState('');
  const [search, setSearch] = useState('');
  const [error, setError] = useState('');
  const [feedback, setFeedback] = useState({ type: '', text: '' });

  // Form state (Cadastro / Edição)
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [form, setForm] = useState({
    name: '',
    description: '',
    categoryId: '',
    price: '',
    sizes: '',
    image: '',
    flavorIds: [],
    extraIds: [],
    available: true,
  });
  const [saving, setSaving] = useState(false);

  const loadProducts = useCallback(async () => {
    const res = await fetch('/api/admin/products');
    if (res.status === 401) {
      onNavigate('/login');
      return;
    }
    if (res.status === 403) {
      setError('Acesso restrito aos perfis Administrador ou Root.');
      return;
    }
    const data = await res.json();
    setProducts(data.products || []);
    setCategories(data.categories || []);
    setFlavors(data.flavors || []);
    setExtras(data.extras || []);
    setAvailableImages(data.availableImages || []);
    if (data.maxImageSizeKb) setMaxImageSizeKb(data.maxImageSizeKb);
    if (data.maxImageSizeLabel) setMaxImageSizeLabel(data.maxImageSizeLabel);
  }, [onNavigate]);

  useEffect(() => {
    loadProducts();
  }, [loadProducts]);

  const catNameById = Object.fromEntries(categories.map((c) => [c._id, c.name]));

  const openCreateModal = () => {
    setEditingId(null);
    setFeedback({ type: '', text: '' });
    setUploadError('');
    setForm({
      name: '',
      description: '',
      categoryId: categories[0]?._id || '',
      price: '',
      sizes: '',
      image: availableImages[0] || '',
      flavorIds: [],
      extraIds: [],
      available: true,
    });
    setModalOpen(true);
  };

  const openEditModal = (prod) => {
    setEditingId(prod._id);
    setFeedback({ type: '', text: '' });
    setUploadError('');
    setForm({
      name: prod.name || '',
      description: prod.description || '',
      categoryId: prod.categoryId || categories[0]?._id || '',
      price: String(prod.price ?? ''),
      sizes: (prod.sizes || []).join(', '),
      image: prod.images?.[0] || '',
      flavorIds: (prod.flavors || []).map((f) => f.flavorId),
      extraIds: (prod.extras || []).map((e) => e.extraId),
      available: Boolean(prod.available),
    });
    setModalOpen(true);
  };

  const toggleSelection = (field, id) => {
    setForm((prev) => ({
      ...prev,
      [field]: prev[field].includes(id) ? prev[field].filter((x) => x !== id) : [...prev[field], id],
    }));
  };

  const handleImageFileChange = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;

    setUploadError('');
    const maxBytes = maxImageSizeKb * 1024;
    if (file.size > maxBytes) {
      setUploadError(`A imagem selecionada excede o tamanho máximo permitido de ${maxImageSizeLabel}.`);
      return;
    }

    setUploadingImage(true);
    try {
      const formData = new FormData();
      formData.append('image', file);
      const res = await fetch('/api/admin/products/upload-image', {
        method: 'POST',
        body: formData,
      });
      const data = await res.json();
      if (!res.ok) {
        setUploadError(data.error || 'Falha ao enviar a imagem.');
        return;
      }
      setForm((prev) => ({ ...prev, image: data.imageUrl }));
    } catch {
      setUploadError('Erro de conexão ao enviar a imagem.');
    } finally {
      setUploadingImage(false);
    }
  };

  const handleSave = async (e) => {
    e.preventDefault();
    setSaving(true);
    setFeedback({ type: '', text: '' });
    try {
      const url = editingId ? `/api/admin/products/${editingId}` : '/api/admin/products';
      const method = editingId ? 'PUT' : 'POST';
      const res = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          ...form,
          price: Number(String(form.price).replace(',', '.')),
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        setFeedback({ type: 'error', text: data.error || 'Erro ao salvar produto.' });
        return;
      }
      setModalOpen(false);
      setFeedback({
        type: 'success',
        text: editingId
          ? 'Produto atualizado com sucesso.'
          : 'Produto cadastrado com sucesso.',
      });
      loadProducts();
    } finally {
      setSaving(false);
    }
  };

  const toggleAvailability = async (prod) => {
    setFeedback({ type: '', text: '' });
    await fetch(`/api/admin/products/${prod._id}/availability`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ available: !prod.available }),
    });
    loadProducts();
  };

  const toggleActive = async (prod) => {
    setFeedback({ type: '', text: '' });
    const nextActive = !prod.active;
    const res = await fetch(`/api/admin/products/${prod._id}/active`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ active: nextActive }),
    });
    if (res.ok) {
      setFeedback({
        type: 'success',
        text: nextActive
          ? `Produto "${prod.name}" reativado e movido para Produtos Ativos.`
          : `Produto "${prod.name}" inativado e movido para Produtos Inativos.`,
      });
    }
    loadProducts();
  };

  const handleDelete = async (prod) => {
    if (!window.confirm(`Deseja excluir permanentemente "${prod.name}"?`)) return;
    setFeedback({ type: '', text: '' });
    const res = await fetch(`/api/admin/products/${prod._id}`, { method: 'DELETE' });
    const data = await res.json();
    if (!res.ok) {
      setFeedback({ type: 'error', text: data.error || 'Não foi possível excluir.' });
      return;
    }
    setFeedback({ type: 'success', text: `Produto "${prod.name}" excluído permanentemente.` });
    loadProducts();
  };

  if (error) {
    return (
      <div className="staff-shell">
        <StaffNav user={user} branding={branding} currentPath={currentRoute} onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
        <div className="staff-main">
          <div className="form-error">{error}</div>
        </div>
      </div>
    );
  }

  const activeProductsList = products.filter((p) => Boolean(p.active));
  const inactiveProductsList = products.filter((p) => !p.active);
  const currentList = isInactiveView ? inactiveProductsList : activeProductsList;

  const filteredProducts = currentList.filter((p) => {
    const q = search.trim().toLowerCase();
    if (!q) return true;
    return (
      (p.name || '').toLowerCase().includes(q) ||
      (catNameById[p.categoryId] || '').toLowerCase().includes(q)
    );
  });

  return (
    <div className="staff-shell">
      <StaffNav user={user} branding={branding} currentPath={currentRoute} onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
      <main className="staff-main">
        <div className="staff-page-head">
          <div>
            <h2>{isInactiveView ? 'Produtos Inativos' : 'Produtos Ativos'}</h2>
            <p className="hint-text">
              {isInactiveView
                ? 'Produtos inativados não aparecem no totem, mas mantêm o histórico de vendas preservado.'
                : 'Gerencie o cardápio ativo, preços, tamanhos, sabores, adicionais e disponibilidade no totem.'}
            </p>
          </div>
          <button className="btn-primary" onClick={openCreateModal}>
            + Cadastrar Produto
          </button>
        </div>

        <div className="subview-switcher">
          <button
            type="button"
            className={`subview-tab ${!isInactiveView ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate('/admin/produtos');
            }}
          >
            Produtos Ativos <span className="subview-count">{activeProductsList.length}</span>
          </button>
          <button
            type="button"
            className={`subview-tab ${isInactiveView ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate('/admin/produtos/inativos');
            }}
          >
            Produtos Inativos <span className="subview-count">{inactiveProductsList.length}</span>
          </button>
        </div>

        {feedback.text && (
          <div className={feedback.type === 'error' ? 'form-error mb-16' : 'form-success mb-16'}>
            {feedback.text}
          </div>
        )}

        <div className="staff-card">
          <div className="cashier-search-row">
            <input
              type="text"
              placeholder={
                isInactiveView
                  ? 'Filtrar produtos inativos por nome ou categoria...'
                  : 'Filtrar produtos ativos por nome ou categoria...'
              }
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </div>

          <div className="admin-products-list">
            {filteredProducts.length === 0 ? (
              <p className="hint-text">
                {search
                  ? `Nenhum produto encontrado para "${search}".`
                  : isInactiveView
                  ? 'Nenhum produto inativo no momento.'
                  : 'Nenhum produto ativo cadastrado.'}
              </p>
            ) : (
              filteredProducts.map((prod) => (
                <div key={prod._id} className={`admin-prod-row ${!prod.active ? 'inactive-row' : ''}`}>
                  <div className="admin-prod-left">
                    <img src={prod.images?.[0] || '/assets/images/logo-mgz.svg'} alt={prod.name} />
                    <div>
                      <div className="admin-prod-title">
                        <strong>{prod.name}</strong>
                        <span className="chip-inline">{catNameById[prod.categoryId] || 'Sem categoria'}</span>
                        {!prod.active && <span className="status-tag inactive">Inativo</span>}
                      </div>
                      <p className="admin-prod-desc">{prod.description}</p>
                      <div className="admin-prod-meta">
                        <strong>{formatBRL(prod.price)}</strong>
                        {prod.sizes?.length > 0 && <span> • Tamanhos: {prod.sizes.join(', ')}</span>}
                        {prod.flavors?.length > 0 && <span> • {prod.flavors.length} sabor(es)</span>}
                        {prod.extras?.length > 0 && <span> • {prod.extras.length} adicional(is)</span>}
                      </div>
                    </div>
                  </div>

                  <div className="admin-prod-actions">
                    <button className="btn-secondary" onClick={() => openEditModal(prod)}>
                      Editar
                    </button>
                    {!isInactiveView && (
                      <button
                        className={prod.available ? 'btn-avail-on' : 'btn-avail-off'}
                        onClick={() => toggleAvailability(prod)}
                      >
                        {prod.available ? 'Disponível' : 'Esgotado'}
                      </button>
                    )}
                    <button
                      className={isInactiveView ? 'btn-avail-on' : 'btn-ghost'}
                      onClick={() => toggleActive(prod)}
                    >
                      {prod.active ? 'Inativar' : 'Reativar'}
                    </button>
                    <button className="btn-danger-outline" onClick={() => handleDelete(prod)}>
                      Excluir
                    </button>
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      </main>

      {modalOpen && (
        <div className="modal-backdrop" onClick={() => setModalOpen(false)}>
          <div className="modal-box" onClick={(e) => e.stopPropagation()}>
            <button className="modal-close" onClick={() => setModalOpen(false)}>
              ✕
            </button>
            <h3>{editingId ? 'Editar Produto' : 'Cadastrar Novo Produto'}</h3>

            <form onSubmit={handleSave} className="auth-form">
              <label>
                Nome do Produto *
                <input
                  type="text"
                  required
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  placeholder="Ex.: Milkshake Ovomaltine"
                />
              </label>

              <div className="form-two-col">
                <label>
                  Categoria *
                  <select
                    required
                    value={form.categoryId}
                    onChange={(e) => setForm({ ...form, categoryId: e.target.value })}
                  >
                    {categories.map((c) => (
                      <option key={c._id} value={c._id}>
                        {c.name}
                      </option>
                    ))}
                  </select>
                </label>

                <label>
                  Preço Base (R$) *
                  <input
                    type="number"
                    step="0.01"
                    min="0.01"
                    required
                    value={form.price}
                    onChange={(e) => setForm({ ...form, price: e.target.value })}
                    placeholder="22.90"
                  />
                </label>
              </div>

              <label>
                Descrição
                <input
                  type="text"
                  value={form.description}
                  onChange={(e) => setForm({ ...form, description: e.target.value })}
                  placeholder="Descrição curta exibida no totem"
                />
              </label>

              <label>
                Tamanhos (separados por vírgula)
                <input
                  type="text"
                  value={form.sizes}
                  onChange={(e) => setForm({ ...form, sizes: e.target.value })}
                  placeholder="Ex.: 300ml, 500ml"
                />
              </label>

              <div className="upload-field-group">
                <span className="upload-field-label">Imagem Ilustrativa do Produto</span>
                <div className="upload-box">
                  <img
                    src={form.image || '/assets/images/logo-mgz.svg'}
                    alt="Prévia do produto"
                    className="upload-preview"
                  />
                  <div className="upload-controls">
                    <label className="upload-btn-label">
                      <input
                        type="file"
                        accept="image/jpeg,image/png,image/webp,image/gif,image/svg+xml"
                        onChange={handleImageFileChange}
                        disabled={uploadingImage}
                      />
                      {uploadingImage ? 'Enviando imagem...' : 'Enviar imagem do computador'}
                    </label>
                    <span className="upload-limit-badge">
                      Tamanho máximo permitido: <strong>{maxImageSizeLabel}</strong>
                    </span>
                    <span className="upload-formats-hint">Formatos aceitos: JPG, PNG, WEBP, GIF ou SVG</span>
                  </div>
                </div>
                {uploadError && <div className="form-error">{uploadError}</div>}
              </div>

              {availableImages.length > 0 && (
                <div className="custom-group">
                  <h4>Ou escolha uma imagem da galeria</h4>
                  <div className="image-picker">
                    {availableImages.map((imgUrl) => (
                      <button
                        type="button"
                        key={imgUrl}
                        className={`img-thumb-btn ${form.image === imgUrl ? 'selected' : ''}`}
                        onClick={() => {
                          setUploadError('');
                          setForm({ ...form, image: imgUrl });
                        }}
                      >
                        <img src={imgUrl} alt="" />
                      </button>
                    ))}
                  </div>
                </div>
              )}

              <div className="custom-group">
                <h4>Sabores Vinculados</h4>
                {flavors.length === 0 ? (
                  <p className="hint-text">
                    Nenhum sabor ativo cadastrado.{' '}
                    <button
                      type="button"
                      className="btn-ghost"
                      onClick={() => {
                        setModalOpen(false);
                        onNavigate('/admin/sabores');
                      }}
                    >
                      Cadastrar sabores →
                    </button>
                  </p>
                ) : (
                  <div className="option-pills">
                    {flavors.map((fl) => (
                      <button
                        type="button"
                        key={fl._id}
                        className={`opt-pill small ${form.flavorIds.includes(fl._id) ? 'selected' : ''}`}
                        onClick={() => toggleSelection('flavorIds', fl._id)}
                      >
                        {fl.name}
                        {fl.available === false ? ' (Esgotado)' : ''}
                      </button>
                    ))}
                  </div>
                )}
              </div>

              <div className="custom-group">
                <h4>Coberturas e Adicionais Vinculados</h4>
                {extras.length === 0 ? (
                  <p className="hint-text">
                    Nenhum adicional ativo cadastrado.{' '}
                    <button
                      type="button"
                      className="btn-ghost"
                      onClick={() => {
                        setModalOpen(false);
                        onNavigate('/admin/extras');
                      }}
                    >
                      Cadastrar adicionais →
                    </button>
                  </p>
                ) : (
                  <div className="option-pills">
                    {extras.map((ex) => (
                      <button
                        type="button"
                        key={ex._id}
                        className={`opt-pill small ${form.extraIds.includes(ex._id) ? 'selected' : ''}`}
                        onClick={() => toggleSelection('extraIds', ex._id)}
                      >
                        {ex.name} ({Number(ex.additionalPrice || 0) > 0 ? `+${formatBRL(ex.additionalPrice)}` : 'Gratuito'})
                        {ex.available === false ? ' (Esgotado)' : ''}
                      </button>
                    ))}
                  </div>
                )}
              </div>

              <label className="checkbox-row">
                <input
                  type="checkbox"
                  checked={form.available}
                  onChange={(e) => setForm({ ...form, available: e.target.checked })}
                />
                Disponível para venda no Totem
              </label>

              {feedback.type === 'error' && <div className="form-error">{feedback.text}</div>}

              <div className="step-actions">
                <button type="button" className="btn-ghost" onClick={() => setModalOpen(false)}>
                  Cancelar
                </button>
                <button type="submit" className="btn-primary" disabled={saving}>
                  {saving ? 'Salvando...' : editingId ? 'Salvar Alterações' : 'Cadastrar Produto'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}

// ==================== CATEGORIAS — CADASTRO E GESTÃO (PROTEGIDO) ====================
export function AdminCategoriesView({ user, branding, initialView = 'active', onUserUpdated, onNavigate, onLogout }) {
  const isInactiveView = initialView === 'inactive';
  const currentRoute = isInactiveView ? '/admin/categorias/inativas' : '/admin/categorias';

  const [categories, setCategories] = useState([]);
  const [search, setSearch] = useState('');
  const [error, setError] = useState('');
  const [feedback, setFeedback] = useState({ type: '', text: '' });

  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [form, setForm] = useState({ name: '', position: '', imageUrl: '', active: true });
  const [maxImageSizeKb, setMaxImageSizeKb] = useState(2048);
  const [maxImageSizeLabel, setMaxImageSizeLabel] = useState('2 MB');
  const [uploadingImage, setUploadingImage] = useState(false);
  const [uploadError, setUploadError] = useState('');
  const [saving, setSaving] = useState(false);

  const loadCategories = useCallback(async () => {
    const res = await fetch('/api/admin/categories');
    if (res.status === 401) {
      onNavigate('/login');
      return;
    }
    if (res.status === 403) {
      setError('Acesso restrito aos perfis Administrador ou Root.');
      return;
    }
    const data = await res.json();
    setCategories(data.categories || []);
    if (data.maxImageSizeKb) setMaxImageSizeKb(data.maxImageSizeKb);
    if (data.maxImageSizeLabel) setMaxImageSizeLabel(data.maxImageSizeLabel);
  }, [onNavigate]);

  useEffect(() => {
    loadCategories();
  }, [loadCategories]);

  const openCreateModal = () => {
    setEditingId(null);
    setFeedback({ type: '', text: '' });
    setUploadError('');
    const nextPos = categories.reduce((max, c) => Math.max(max, Number(c.position || 0)), 0) + 1;
    setForm({ name: '', position: String(nextPos), imageUrl: '', active: true });
    setModalOpen(true);
  };

  const openEditModal = (cat) => {
    setEditingId(cat._id);
    setFeedback({ type: '', text: '' });
    setUploadError('');
    setForm({
      name: cat.name || '',
      position: String(cat.position ?? 1),
      imageUrl: cat.imageUrl || '',
      active: Boolean(cat.active),
    });
    setModalOpen(true);
  };

  const handleCategoryImageChange = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;

    setUploadError('');
    const maxBytes = maxImageSizeKb * 1024;
    if (file.size > maxBytes) {
      setUploadError(`A imagem selecionada excede o tamanho máximo permitido de ${maxImageSizeLabel}.`);
      return;
    }

    setUploadingImage(true);
    try {
      const formData = new FormData();
      formData.append('image', file);
      const res = await fetch('/api/admin/categories/upload-image', {
        method: 'POST',
        body: formData,
      });
      const data = await res.json();
      if (!res.ok) {
        setUploadError(data.error || 'Falha ao enviar a imagem da categoria.');
        return;
      }
      setForm((prev) => ({ ...prev, imageUrl: data.imageUrl }));
    } catch {
      setUploadError('Erro de conexão ao enviar a imagem da categoria.');
    } finally {
      setUploadingImage(false);
    }
  };

  const handleSave = async (e) => {
    e.preventDefault();
    setSaving(true);
    setFeedback({ type: '', text: '' });
    try {
      const url = editingId ? `/api/admin/categories/${editingId}` : '/api/admin/categories';
      const method = editingId ? 'PUT' : 'POST';
      const res = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          name: form.name,
          position: form.position !== '' ? Number(form.position) : null,
          imageUrl: form.imageUrl,
          active: form.active,
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        setFeedback({ type: 'error', text: data.error || 'Erro ao salvar categoria.' });
        return;
      }
      setModalOpen(false);
      setFeedback({
        type: 'success',
        text: editingId ? 'Categoria atualizada com sucesso.' : 'Categoria cadastrada com sucesso.',
      });
      loadCategories();
    } finally {
      setSaving(false);
    }
  };

  const toggleActive = async (cat) => {
    setFeedback({ type: '', text: '' });
    const nextActive = !cat.active;
    const res = await fetch(`/api/admin/categories/${cat._id}/active`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ active: nextActive }),
    });
    if (res.ok) {
      setFeedback({
        type: 'success',
        text: nextActive
          ? `Categoria "${cat.name}" reativada e movida para Categorias Ativas.`
          : `Categoria "${cat.name}" inativada e movida para Categorias Inativas.`,
      });
    }
    loadCategories();
  };

  const handleDelete = async (cat) => {
    if (!window.confirm(`Deseja excluir permanentemente a categoria "${cat.name}"?`)) return;
    setFeedback({ type: '', text: '' });
    const res = await fetch(`/api/admin/categories/${cat._id}`, { method: 'DELETE' });
    const data = await res.json();
    if (!res.ok) {
      setFeedback({ type: 'error', text: data.error || 'Não foi possível excluir a categoria.' });
      return;
    }
    setFeedback({ type: 'success', text: `Categoria "${cat.name}" excluída permanentemente.` });
    loadCategories();
  };

  if (error) {
    return (
      <div className="staff-shell">
        <StaffNav user={user} branding={branding} currentPath={currentRoute} onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
        <div className="staff-main">
          <div className="form-error">{error}</div>
        </div>
      </div>
    );
  }

  const activeList = categories.filter((c) => Boolean(c.active));
  const inactiveList = categories.filter((c) => !c.active);
  const currentList = isInactiveView ? inactiveList : activeList;

  const filtered = currentList.filter((c) => {
    const q = search.trim().toLowerCase();
    return !q || (c.name || '').toLowerCase().includes(q);
  });

  return (
    <div className="staff-shell">
      <StaffNav user={user} branding={branding} currentPath={currentRoute} onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
      <main className="staff-main">
        <div className="staff-page-head">
          <div>
            <h2>{isInactiveView ? 'Categorias Inativas' : 'Categorias Ativas'}</h2>
            <p className="hint-text">
              {isInactiveView
                ? 'Categorias inativas não são exibidas no menu lateral do totem.'
                : 'Cadastre, edite e defina a ordem das categorias exibidas no cardápio do totem.'}
            </p>
          </div>
          <button className="btn-primary" onClick={openCreateModal}>
            + Cadastrar Categoria
          </button>
        </div>

        <div className="subview-switcher">
          <button
            type="button"
            className={`subview-tab ${!isInactiveView ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate('/admin/categorias');
            }}
          >
            Categorias Ativas <span className="subview-count">{activeList.length}</span>
          </button>
          <button
            type="button"
            className={`subview-tab ${isInactiveView ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate('/admin/categorias/inativas');
            }}
          >
            Categorias Inativas <span className="subview-count">{inactiveList.length}</span>
          </button>
        </div>

        {feedback.text && (
          <div className={feedback.type === 'error' ? 'form-error mb-16' : 'form-success mb-16'}>
            {feedback.text}
          </div>
        )}

        <div className="staff-card">
          <div className="cashier-search-row">
            <input
              type="text"
              placeholder="Buscar categoria pelo nome..."
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </div>

          <div className="admin-products-list">
            {filtered.length === 0 ? (
              <p className="hint-text">
                {search
                  ? `Nenhuma categoria encontrada para "${search}".`
                  : isInactiveView
                  ? 'Nenhuma categoria inativa no momento.'
                  : 'Nenhuma categoria ativa cadastrada.'}
              </p>
            ) : (
              filtered.map((cat) => (
                <div key={cat._id} className={`admin-prod-row ${!cat.active ? 'inactive-row' : ''}`}>
                  <div className="admin-prod-left">
                    {cat.imageUrl ? (
                      <img src={cat.imageUrl} alt={cat.name} className="cat-list-icon" />
                    ) : (
                      <div className="cat-pos-badge">#{cat.position ?? '-'}</div>
                    )}
                    <div>
                      <div className="admin-prod-title">
                        <strong>{cat.name}</strong>
                        {!cat.active && <span className="status-tag inactive">Inativa</span>}
                      </div>
                      <div className="admin-prod-meta">
                        Ordem no menu: <strong>{cat.position ?? '-'}</strong> •{' '}
                        <strong>{cat.productCount ?? 0}</strong> produto(s) vinculado(s)
                      </div>
                    </div>
                  </div>

                  <div className="admin-prod-actions">
                    <button className="btn-secondary" onClick={() => openEditModal(cat)}>
                      Editar
                    </button>
                    <button
                      className={isInactiveView ? 'btn-avail-on' : 'btn-ghost'}
                      onClick={() => toggleActive(cat)}
                    >
                      {cat.active ? 'Inativar' : 'Reativar'}
                    </button>
                    <button className="btn-danger-outline" onClick={() => handleDelete(cat)}>
                      Excluir
                    </button>
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      </main>

      {modalOpen && (
        <div className="modal-backdrop" onClick={() => setModalOpen(false)}>
          <div className="modal-box" onClick={(e) => e.stopPropagation()}>
            <button className="modal-close" onClick={() => setModalOpen(false)}>
              ✕
            </button>
            <h3>{editingId ? 'Editar Categoria' : 'Cadastrar Nova Categoria'}</h3>

            <form onSubmit={handleSave} className="auth-form">
              <label>
                Nome da Categoria *
                <input
                  type="text"
                  required
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  placeholder="Ex.: Picolés, Sobremesas, Cafés"
                />
              </label>

              <label>
                Ordem de Exibição no Totem
                <input
                  type="number"
                  min="1"
                  value={form.position}
                  onChange={(e) => setForm({ ...form, position: e.target.value })}
                  placeholder="Ex.: 1, 2, 3..."
                />
              </label>

              <div className="upload-field-group">
                <span className="upload-field-label">Ícone / Imagem da Categoria</span>
                <div className="upload-box">
                  {form.imageUrl ? (
                    <img
                      src={form.imageUrl}
                      alt={form.name || 'Prévia da categoria'}
                      className="logo-upload-preview"
                    />
                  ) : (
                    <div className="cat-pos-badge">{(form.name || '?').trim().charAt(0).toUpperCase() || '?'}</div>
                  )}
                  <div className="upload-controls">
                    <label className="upload-btn-label">
                      <input
                        type="file"
                        accept="image/jpeg,image/png,image/webp,image/gif,image/svg+xml"
                        onChange={handleCategoryImageChange}
                        disabled={uploadingImage}
                      />
                      {uploadingImage ? 'Enviando imagem...' : 'Enviar ícone/imagem'}
                    </label>
                    {form.imageUrl && (
                      <button
                        type="button"
                        className="btn-ghost"
                        onClick={() => setForm((prev) => ({ ...prev, imageUrl: '' }))}
                      >
                        Remover imagem
                      </button>
                    )}
                    <span className="upload-limit-badge">
                      Tamanho máximo permitido: <strong>{maxImageSizeLabel}</strong>
                    </span>
                    <span className="upload-formats-hint">Formatos aceitos: JPG, PNG, WEBP, GIF ou SVG</span>
                  </div>
                </div>
                {uploadError && <div className="form-error">{uploadError}</div>}
              </div>

              <label className="checkbox-row">
                <input
                  type="checkbox"
                  checked={form.active}
                  onChange={(e) => setForm({ ...form, active: e.target.checked })}
                />
                Categoria ativa no menu do totem
              </label>

              {feedback.type === 'error' && <div className="form-error">{feedback.text}</div>}

              <div className="step-actions">
                <button type="button" className="btn-ghost" onClick={() => setModalOpen(false)}>
                  Cancelar
                </button>
                <button type="submit" className="btn-primary" disabled={saving}>
                  {saving ? 'Salvando...' : editingId ? 'Salvar Alterações' : 'Cadastrar Categoria'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}

// ==================== SABORES E COMPLEMENTOS — GESTÃO (RF18 / RF15) ====================
export function AdminFlavorsExtrasView({
  user,
  branding,
  initialSection = 'flavors',
  initialView = 'active',
  onUserUpdated,
  onNavigate,
  onLogout,
}) {
  const isExtras = initialSection === 'extras';
  const isInactiveView = initialView === 'inactive';
  const currentRoute = isExtras
    ? isInactiveView
      ? '/admin/extras/inativos'
      : '/admin/extras'
    : isInactiveView
    ? '/admin/sabores/inativos'
    : '/admin/sabores';

  const [flavors, setFlavors] = useState([]);
  const [extras, setExtras] = useState([]);
  const [search, setSearch] = useState('');
  const [error, setError] = useState('');
  const [feedback, setFeedback] = useState({ type: '', text: '' });

  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [form, setForm] = useState({
    name: '',
    description: '',
    additionalPrice: '0.00',
    available: true,
    active: true,
  });
  const [saving, setSaving] = useState(false);

  const loadAll = useCallback(async () => {
    const [resFl, resEx] = await Promise.all([
      fetch('/api/admin/flavors'),
      fetch('/api/admin/extras'),
    ]);
    if (resFl.status === 401 || resEx.status === 401) {
      onNavigate('/login');
      return;
    }
    if (resFl.status === 403 || resEx.status === 403) {
      setError('Acesso restrito aos perfis Administrador ou Root.');
      return;
    }
    const [dataFl, dataEx] = await Promise.all([resFl.json(), resEx.json()]);
    setFlavors(dataFl.flavors || []);
    setExtras(dataEx.extras || []);
  }, [onNavigate]);

  useEffect(() => {
    loadAll();
  }, [loadAll]);

  const openCreateModal = () => {
    setEditingId(null);
    setFeedback({ type: '', text: '' });
    setForm({
      name: '',
      description: '',
      additionalPrice: '0.00',
      available: true,
      active: true,
    });
    setModalOpen(true);
  };

  const openEditModal = (item) => {
    setEditingId(item._id);
    setFeedback({ type: '', text: '' });
    setForm({
      name: item.name || '',
      description: item.description || '',
      additionalPrice: isExtras ? String(Number(item.additionalPrice || 0).toFixed(2)) : '0.00',
      available: Boolean(item.available),
      active: Boolean(item.active),
    });
    setModalOpen(true);
  };

  const handleSave = async (e) => {
    e.preventDefault();
    setSaving(true);
    setFeedback({ type: '', text: '' });
    try {
      const base = isExtras ? '/api/admin/extras' : '/api/admin/flavors';
      const url = editingId ? `${base}/${editingId}` : base;
      const method = editingId ? 'PUT' : 'POST';
      const payload = isExtras
        ? {
            name: form.name,
            description: form.description,
            additionalPrice: Number(String(form.additionalPrice).replace(',', '.')),
            available: form.available,
            active: form.active,
          }
        : {
            name: form.name,
            description: form.description,
            available: form.available,
            active: form.active,
          };

      const res = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      if (!res.ok) {
        setFeedback({ type: 'error', text: data.error || 'Erro ao salvar registro.' });
        return;
      }
      setModalOpen(false);
      const label = isExtras ? 'Complemento/adicional' : 'Sabor';
      setFeedback({
        type: 'success',
        text: editingId ? `${label} atualizado com sucesso.` : `${label} cadastrado com sucesso.`,
      });
      loadAll();
    } finally {
      setSaving(false);
    }
  };

  const toggleAvailability = async (item) => {
    setFeedback({ type: '', text: '' });
    const base = isExtras ? '/api/admin/extras' : '/api/admin/flavors';
    const nextAvail = !item.available;
    const res = await fetch(`${base}/${item._id}/availability`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ available: nextAvail }),
    });
    if (res.ok) {
      const label = isExtras ? 'Complemento' : 'Sabor';
      setFeedback({
        type: 'success',
        text: `${label} "${item.name}" marcado como ${nextAvail ? 'Disponível' : 'Esgotado'} no Totem.`,
      });
    }
    loadAll();
  };

  const toggleActive = async (item) => {
    setFeedback({ type: '', text: '' });
    const base = isExtras ? '/api/admin/extras' : '/api/admin/flavors';
    const nextActive = !item.active;
    const res = await fetch(`${base}/${item._id}/active`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ active: nextActive }),
    });
    if (res.ok) {
      const label = isExtras ? 'Complemento' : 'Sabor';
      setFeedback({
        type: 'success',
        text: nextActive
          ? `${label} "${item.name}" reativado.`
          : `${label} "${item.name}" inativado e ocultado do Totem.`,
      });
    }
    loadAll();
  };

  const handleDelete = async (item) => {
    const label = isExtras ? 'o complemento' : 'o sabor';
    if (!window.confirm(`Deseja excluir permanentemente ${label} "${item.name}"?`)) return;
    setFeedback({ type: '', text: '' });
    const base = isExtras ? '/api/admin/extras' : '/api/admin/flavors';
    const res = await fetch(`${base}/${item._id}`, { method: 'DELETE' });
    const data = await res.json();
    if (!res.ok) {
      setFeedback({ type: 'error', text: data.error || 'Não foi possível excluir.' });
      return;
    }
    setFeedback({ type: 'success', text: `"${item.name}" excluído permanentemente.` });
    loadAll();
  };

  if (error) {
    return (
      <div className="staff-shell">
        <StaffNav user={user} branding={branding} currentPath={currentRoute} onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
        <div className="staff-main">
          <div className="form-error">{error}</div>
        </div>
      </div>
    );
  }

  const sourceList = isExtras ? extras : flavors;
  const activeList = sourceList.filter((item) => Boolean(item.active));
  const inactiveList = sourceList.filter((item) => !item.active);
  const currentList = isInactiveView ? inactiveList : activeList;

  const filtered = currentList.filter((item) => {
    const q = search.trim().toLowerCase();
    if (!q) return true;
    return (
      (item.name || '').toLowerCase().includes(q) ||
      (item.description || '').toLowerCase().includes(q)
    );
  });

  const activeFlavorsCount = flavors.filter((f) => Boolean(f.active)).length;
  const activeExtrasCount = extras.filter((e) => Boolean(e.active)).length;

  return (
    <div className="staff-shell">
      <StaffNav user={user} branding={branding} currentPath={currentRoute} onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
      <main className="staff-main">
        <div className="staff-page-head">
          <div>
            <h2>
              {isExtras
                ? isInactiveView
                  ? 'Complementos e Adicionais Inativos'
                  : 'Complementos e Adicionais Ativos'
                : isInactiveView
                ? 'Sabores Inativos'
                : 'Sabores Ativos'}
            </h2>
            <p className="hint-text">
              {isExtras
                ? 'Cadastre coberturas, caldas e adicionais com preço extra e controle a disponibilidade no totem.'
                : 'Cadastre sabores de massa/recheio vinculados aos produtos e marque itens esgotados em tempo real.'}
            </p>
          </div>
          <button className="btn-primary" onClick={openCreateModal}>
            {isExtras ? '+ Cadastrar Adicional' : '+ Cadastrar Sabor'}
          </button>
        </div>

        <div className="subview-switcher">
          <button
            type="button"
            className={`subview-tab ${!isExtras ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate('/admin/sabores');
            }}
          >
            Sabores <span className="subview-count">{activeFlavorsCount}</span>
          </button>
          <button
            type="button"
            className={`subview-tab ${isExtras ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate('/admin/extras');
            }}
          >
            Coberturas &amp; Adicionais <span className="subview-count">{activeExtrasCount}</span>
          </button>
        </div>

        <div className="subview-switcher">
          <button
            type="button"
            className={`subview-tab ${!isInactiveView ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate(isExtras ? '/admin/extras' : '/admin/sabores');
            }}
          >
            Ativos <span className="subview-count">{activeList.length}</span>
          </button>
          <button
            type="button"
            className={`subview-tab ${isInactiveView ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate(isExtras ? '/admin/extras/inativos' : '/admin/sabores/inativos');
            }}
          >
            Inativos <span className="subview-count">{inactiveList.length}</span>
          </button>
        </div>

        {feedback.text && (
          <div className={feedback.type === 'error' ? 'form-error mb-16' : 'form-success mb-16'}>
            {feedback.text}
          </div>
        )}

        <div className="staff-card">
          <div className="cashier-search-row">
            <input
              type="text"
              placeholder={
                isExtras
                  ? 'Filtrar coberturas e adicionais por nome ou descrição...'
                  : 'Filtrar sabores por nome ou descrição...'
              }
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </div>

          <div className="admin-products-list">
            {filtered.length === 0 ? (
              <p className="hint-text">
                {search
                  ? `Nenhum registro encontrado para "${search}".`
                  : isInactiveView
                  ? isExtras
                    ? 'Nenhum complemento inativo no momento.'
                    : 'Nenhum sabor inativo no momento.'
                  : isExtras
                  ? 'Nenhum complemento/adicional ativo cadastrado ainda.'
                  : 'Nenhum sabor ativo cadastrado ainda.'}
              </p>
            ) : (
              filtered.map((item) => (
                <div key={item._id} className={`admin-prod-row ${!item.active ? 'inactive-row' : ''}`}>
                  <div className="admin-prod-left">
                    <div className="cat-pos-badge">
                      {(item.name || '?').trim().charAt(0).toUpperCase()}
                    </div>
                    <div>
                      <div className="admin-prod-title">
                        <strong>{item.name}</strong>
                        {isExtras && (
                          <span className="chip-inline">
                            {Number(item.additionalPrice || 0) > 0
                              ? `+${formatBRL(item.additionalPrice)}`
                              : 'Gratuito'}
                          </span>
                        )}
                        <span className="chip-inline">
                          {item.productCount || 0} produto(s) vinculado(s)
                        </span>
                        {!item.active && <span className="status-tag inactive">Inativo</span>}
                      </div>
                      {item.description && <p className="admin-prod-desc">{item.description}</p>}
                    </div>
                  </div>

                  <div className="admin-prod-actions">
                    <button className="btn-secondary" onClick={() => openEditModal(item)}>
                      Editar
                    </button>
                    {!isInactiveView && (
                      <button
                        className={item.available ? 'btn-avail-on' : 'btn-avail-off'}
                        onClick={() => toggleAvailability(item)}
                      >
                        {item.available ? 'Disponível' : 'Esgotado'}
                      </button>
                    )}
                    <button
                      className={isInactiveView ? 'btn-avail-on' : 'btn-ghost'}
                      onClick={() => toggleActive(item)}
                    >
                      {item.active ? 'Inativar' : 'Reativar'}
                    </button>
                    <button className="btn-danger-outline" onClick={() => handleDelete(item)}>
                      Excluir
                    </button>
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      </main>

      {modalOpen && (
        <div className="modal-backdrop" onClick={() => setModalOpen(false)}>
          <div className="modal-box" onClick={(e) => e.stopPropagation()}>
            <button className="modal-close" onClick={() => setModalOpen(false)}>
              ✕
            </button>
            <h3>
              {editingId
                ? isExtras
                  ? 'Editar Complemento / Adicional'
                  : 'Editar Sabor'
                : isExtras
                ? 'Cadastrar Complemento / Adicional'
                : 'Cadastrar Novo Sabor'}
            </h3>

            <form onSubmit={handleSave} className="auth-form">
              <label>
                {isExtras ? 'Nome do Complemento / Adicional *' : 'Nome do Sabor *'}
                <input
                  type="text"
                  required
                  maxLength={80}
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  placeholder={isExtras ? 'Ex.: Calda de Chocolate, Granola, Leite Ninho' : 'Ex.: Morango, Chocolate Belga, Pistache'}
                />
              </label>

              {isExtras && (
                <label>
                  Preço Adicional (R$) *
                  <input
                    type="number"
                    step="0.01"
                    min="0"
                    required
                    value={form.additionalPrice}
                    onChange={(e) => setForm({ ...form, additionalPrice: e.target.value })}
                    placeholder="0.00 (use 0 para gratuito)"
                  />
                </label>
              )}

              <label>
                Descrição (opcional)
                <input
                  type="text"
                  value={form.description}
                  onChange={(e) => setForm({ ...form, description: e.target.value })}
                  placeholder={
                    isExtras
                      ? 'Ex.: Cobertura quente servida por cima'
                      : 'Ex.: Sabor artesanal sem lactose'
                  }
                />
              </label>

              <label className="checkbox-row">
                <input
                  type="checkbox"
                  checked={form.available}
                  onChange={(e) => setForm({ ...form, available: e.target.checked })}
                />
                Disponível para seleção no Totem (desmarque para marcar como Esgotado)
              </label>

              <label className="checkbox-row">
                <input
                  type="checkbox"
                  checked={form.active}
                  onChange={(e) => setForm({ ...form, active: e.target.checked })}
                />
                Ativo no catálogo
              </label>

              {feedback.type === 'error' && <div className="form-error">{feedback.text}</div>}

              <div className="step-actions">
                <button type="button" className="btn-ghost" onClick={() => setModalOpen(false)}>
                  Cancelar
                </button>
                <button type="submit" className="btn-primary" disabled={saving}>
                  {saving
                    ? 'Salvando...'
                    : editingId
                    ? 'Salvar Alterações'
                    : isExtras
                    ? 'Cadastrar Adicional'
                    : 'Cadastrar Sabor'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}

// ==================== USUÁRIOS — GERENCIAMENTO (PROTEGIDO) ====================
export function AdminUsersView({ user, branding, initialView = 'active', onUserUpdated, onNavigate, onLogout }) {
  const isInactiveView = initialView === 'inactive';
  const currentRoute = isInactiveView ? '/admin/usuarios/inativos' : '/admin/usuarios';
  const isRootActor = user?.role === 'root';

  const [users, setUsers] = useState([]);
  const [search, setSearch] = useState('');
  const [roleFilter, setRoleFilter] = useState('');
  const [error, setError] = useState('');
  const [feedback, setFeedback] = useState({ type: '', text: '' });

  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [form, setForm] = useState({
    name: '',
    user: '',
    role: 'caixa',
    password: '',
    active: true,
  });
  const [saving, setSaving] = useState(false);

  const loadUsers = useCallback(async () => {
    const res = await fetch('/api/admin/users');
    if (res.status === 401) {
      onNavigate('/login');
      return;
    }
    if (res.status === 403) {
      setError('Acesso restrito aos perfis Administrador ou Root.');
      return;
    }
    const data = await res.json();
    setUsers(data.users || []);
  }, [onNavigate]);

  useEffect(() => {
    loadUsers();
  }, [loadUsers]);

  const roleLabel = (role) => {
    if (role === 'root') return 'Root';
    if (role === 'admin') return 'Administrador';
    return 'Caixa';
  };

  const openCreateModal = () => {
    setEditingId(null);
    setFeedback({ type: '', text: '' });
    setForm({ name: '', user: '', role: 'caixa', password: '', active: true });
    setModalOpen(true);
  };

  const openEditModal = (u) => {
    setEditingId(u._id);
    setFeedback({ type: '', text: '' });
    setForm({
      name: u.name || '',
      user: u.user || '',
      role: u.role || 'caixa',
      password: '',
      active: Boolean(u.active),
    });
    setModalOpen(true);
  };

  const handleSave = async (e) => {
    e.preventDefault();
    setSaving(true);
    setFeedback({ type: '', text: '' });
    try {
      const url = editingId ? `/api/admin/users/${editingId}` : '/api/admin/users';
      const method = editingId ? 'PUT' : 'POST';
      const res = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(form),
      });
      const data = await res.json();
      if (!res.ok) {
        setFeedback({ type: 'error', text: data.error || 'Erro ao salvar usuário.' });
        return;
      }
      setModalOpen(false);
      setFeedback({
        type: 'success',
        text: editingId ? 'Usuário atualizado com sucesso.' : 'Usuário cadastrado com sucesso.',
      });
      loadUsers();
    } finally {
      setSaving(false);
    }
  };

  const toggleActive = async (targetUser) => {
    setFeedback({ type: '', text: '' });
    const nextActive = !targetUser.active;
    const res = await fetch(`/api/admin/users/${targetUser._id}/active`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ active: nextActive }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      setFeedback({ type: 'error', text: data.error || 'Não foi possível alterar o status do usuário.' });
      return;
    }
    setFeedback({
      type: 'success',
      text: nextActive
        ? `Usuário "${targetUser.name}" reativado e movido para Usuários Ativos.`
        : `Usuário "${targetUser.name}" inativado e movido para Usuários Inativos.`,
    });
    loadUsers();
  };

  if (error) {
    return (
      <div className="staff-shell">
        <StaffNav user={user} branding={branding} currentPath={currentRoute} onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
        <div className="staff-main">
          <div className="form-error">{error}</div>
        </div>
      </div>
    );
  }

  const activeList = users.filter((u) => Boolean(u.active));
  const inactiveList = users.filter((u) => !u.active);
  const currentList = isInactiveView ? inactiveList : activeList;

  const filtered = currentList.filter((u) => {
    if (roleFilter && u.role !== roleFilter) return false;
    const q = search.trim().toLowerCase();
    if (!q) return true;
    return (u.name || '').toLowerCase().includes(q) || (u.user || '').toLowerCase().includes(q);
  });

  return (
    <div className="staff-shell">
      <StaffNav user={user} branding={branding} currentPath={currentRoute} onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
      <main className="staff-main">
        <div className="staff-page-head">
          <div>
            <h2>{isInactiveView ? 'Usuários Inativos' : 'Usuários Ativos'}</h2>
            <p className="hint-text">
              {isInactiveView
                ? 'Usuários inativos não conseguem acessar o sistema até serem reativados.'
                : 'Cadastre, edite e gerencie o perfil de acesso dos usuários da equipe.'}
            </p>
          </div>
          <button className="btn-primary" onClick={openCreateModal}>
            + Cadastrar Usuário
          </button>
        </div>

        <div className="subview-switcher">
          <button
            type="button"
            className={`subview-tab ${!isInactiveView ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate('/admin/usuarios');
            }}
          >
            Usuários Ativos <span className="subview-count">{activeList.length}</span>
          </button>
          <button
            type="button"
            className={`subview-tab ${isInactiveView ? 'active' : ''}`}
            onClick={() => {
              setFeedback({ type: '', text: '' });
              setSearch('');
              onNavigate('/admin/usuarios/inativos');
            }}
          >
            Usuários Inativos <span className="subview-count">{inactiveList.length}</span>
          </button>
        </div>

        {feedback.text && (
          <div className={feedback.type === 'error' ? 'form-error mb-16' : 'form-success mb-16'}>
            {feedback.text}
          </div>
        )}

        <div className="staff-card">
          <div className="cashier-search-row">
            <input
              type="text"
              placeholder="Buscar por nome ou login..."
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
            <select
              className="inline-filter-select"
              value={roleFilter}
              onChange={(e) => setRoleFilter(e.target.value)}
            >
              <option value="">Todos os perfis</option>
              <option value="admin">Administrador</option>
              <option value="caixa">Caixa</option>
              {isRootActor && <option value="root">Root</option>}
            </select>
          </div>

          <div className="admin-products-list">
            {filtered.length === 0 ? (
              <p className="hint-text">
                {search || roleFilter
                  ? 'Nenhum usuário encontrado para o filtro aplicado.'
                  : isInactiveView
                  ? 'Nenhum usuário inativo no momento.'
                  : 'Nenhum usuário ativo encontrado.'}
              </p>
            ) : (
              filtered.map((u) => {
                const isSelf = u._id === user?.id;
                return (
                  <div key={u._id} className={`admin-prod-row ${!u.active ? 'inactive-row' : ''}`}>
                    <div className="admin-prod-left">
                      <div className={`user-avatar-badge role-${u.role}`}>
                        {(u.name || u.user || '?').slice(0, 2).toUpperCase()}
                      </div>
                      <div>
                        <div className="admin-prod-title">
                          <strong>{u.name}</strong>
                          <span className={`role-pill role-${u.role}`}>{roleLabel(u.role)}</span>
                          {isSelf && <span className="chip-inline">Sua conta</span>}
                          {!u.active && <span className="status-tag inactive">Inativo</span>}
                        </div>
                        <div className="admin-prod-meta">
                          Login: <strong>@{u.user}</strong>
                        </div>
                      </div>
                    </div>

                    <div className="admin-prod-actions">
                      <button className="btn-secondary" onClick={() => openEditModal(u)}>
                        Editar
                      </button>
                      <button
                        className={isInactiveView ? 'btn-avail-on' : 'btn-danger-outline'}
                        disabled={isSelf && u.active}
                        title={isSelf && u.active ? 'Você não pode inativar sua própria conta' : ''}
                        onClick={() => toggleActive(u)}
                      >
                        {u.active ? 'Inativar' : 'Reativar'}
                      </button>
                    </div>
                  </div>
                );
              })
            )}
          </div>
        </div>
      </main>

      {modalOpen && (
        <div className="modal-backdrop" onClick={() => setModalOpen(false)}>
          <div className="modal-box" onClick={(e) => e.stopPropagation()}>
            <button className="modal-close" onClick={() => setModalOpen(false)}>
              ✕
            </button>
            <h3>{editingId ? 'Editar Usuário' : 'Cadastrar Novo Usuário'}</h3>

            <form onSubmit={handleSave} className="auth-form">
              <label>
                Nome Completo *
                <input
                  type="text"
                  required
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  placeholder="Ex.: Maria Oliveira"
                />
              </label>

              <div className="form-two-col">
                <label>
                  Usuário (Login) *
                  <input
                    type="text"
                    required
                    value={form.user}
                    onChange={(e) => setForm({ ...form, user: e.target.value })}
                    placeholder="Ex.: maria.caixa"
                  />
                </label>

                <label>
                  Perfil de Acesso *
                  <select
                    required
                    value={form.role}
                    onChange={(e) => setForm({ ...form, role: e.target.value })}
                  >
                    <option value="caixa">Caixa</option>
                    <option value="admin">Administrador</option>
                    {isRootActor && <option value="root">Root</option>}
                  </select>
                </label>
              </div>

              <label>
                {editingId ? 'Nova Senha (deixe em branco para manter a atual)' : 'Senha * (mínimo 6 caracteres)'}
                <input
                  type="password"
                  required={!editingId}
                  minLength={editingId ? 0 : 6}
                  value={form.password}
                  onChange={(e) => setForm({ ...form, password: e.target.value })}
                  placeholder={editingId ? 'Opcional — digite apenas se quiser alterar' : 'Digite a senha de acesso'}
                />
              </label>

              {!(editingId && editingId === user?.id) && (
                <label className="checkbox-row">
                  <input
                    type="checkbox"
                    checked={form.active}
                    onChange={(e) => setForm({ ...form, active: e.target.checked })}
                  />
                  Usuário ativo no sistema
                </label>
              )}

              {feedback.type === 'error' && <div className="form-error">{feedback.text}</div>}

              <div className="step-actions">
                <button type="button" className="btn-ghost" onClick={() => setModalOpen(false)}>
                  Cancelar
                </button>
                <button type="submit" className="btn-primary" disabled={saving}>
                  {saving ? 'Salvando...' : editingId ? 'Salvar Alterações' : 'Cadastrar Usuário'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}

// ==================== CAIXA (PROTEGIDO) ====================
export function CashierView({ user, branding, onUserUpdated, onNavigate, onLogout }) {
  const [data, setData] = useState({ pendingCash: [], activePaid: [], deliveredToday: [] });
  const [passwordFilter, setPasswordFilter] = useState('');
  const [paidFilter, setPaidFilter] = useState('');
  const [paidTab, setPaidTab] = useState('active'); // active | delivered
  const [confirmModal, setConfirmModal] = useState(null); // { type: 'confirm' | 'cancel', order }
  const [processingModal, setProcessingModal] = useState(false);
  const [reprintingKey, setReprintingKey] = useState('');
  const [recallingId, setRecallingId] = useState('');
  const [scanningBarcode, setScanningBarcode] = useState(false);
  const [reprintPreview, setReprintPreview] = useState(null);
  const [feedback, setFeedback] = useState({ type: '', text: '' });
  const barcodeInputRef = useRef(null);

  const loadOrders = useCallback(async () => {
    const res = await fetch('/api/cashier/orders');
    if (res.status === 401) {
      onNavigate('/login');
      return;
    }
    if (res.ok) setData(await res.json());
  }, [onNavigate]);

  useEffect(() => {
    loadOrders();
    const id = setInterval(loadOrders, 8000);
    return () => clearInterval(id);
  }, [loadOrders]);

  const postAction = async (url) => {
    const res = await fetch(url, { method: 'POST' });
    loadOrders();
    return res;
  };

  const handleReprint = async (order, type) => {
    const key = `${order._id}-${type}`;
    setReprintingKey(key);
    setFeedback({ type: '', text: '' });
    try {
      const res = await fetch(`/api/cashier/orders/${order._id}/reprint`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ type }),
      });
      const body = await res.json().catch(() => ({}));
      if (!res.ok) {
        setFeedback({ type: 'error', text: body.error || 'Não foi possível reimprimir o pedido.' });
        return;
      }
      setReprintPreview(body.receipt);
      const ticketLabel = `#${String(order.requestNumber).padStart(3, '0')}`;
      setFeedback({
        type: 'success',
        text:
          type === 'customer'
            ? `2ª via do Cupom do Cliente (Senha ${ticketLabel}) enviada para impressão.`
            : `2ª via da Comanda da Cozinha (Senha ${ticketLabel}) enviada para impressão.`,
      });
    } finally {
      setReprintingKey('');
    }
  };

  const executeConfirmedCashAction = async () => {
    if (!confirmModal) return;
    setProcessingModal(true);
    setFeedback({ type: '', text: '' });
    try {
      const { type, order } = confirmModal;
      const endpoint =
        type === 'confirm'
          ? `/api/cashier/orders/${order._id}/confirm`
          : `/api/cashier/orders/${order._id}/cancel`;

      const res = await fetch(endpoint, { method: 'POST' });
      const body = await res.json().catch(() => ({}));
      const ticketLabel = `#${String(order.requestNumber).padStart(3, '0')}`;

      if (!res.ok) {
        setFeedback({ type: 'error', text: body.error || 'Não foi possível concluir a operação.' });
      } else {
        setFeedback({
          type: 'success',
          text:
            type === 'confirm'
              ? `Pagamento da Senha ${ticketLabel} confirmado! Pedido liberado para preparo na cozinha.`
              : `Pedido da Senha ${ticketLabel} cancelado com sucesso.`,
        });
      }
      setConfirmModal(null);
      loadOrders();
    } finally {
      setProcessingModal(false);
    }
  };

  const handleRecallOrder = async (order) => {
    setRecallingId(order._id);
    setFeedback({ type: '', text: '' });
    try {
      const res = await fetch(`/api/cashier/orders/${order._id}/recall`, { method: 'POST' });
      const body = await res.json().catch(() => ({}));
      const ticketLabel = `#${String(order.requestNumber).padStart(3, '0')}`;
      if (!res.ok) {
        setFeedback({ type: 'error', text: body.error || 'Não foi possível rechamar a senha.' });
        return;
      }
      setFeedback({
        type: 'success',
        text: `Senha ${ticketLabel} rechamada no Painel de Senhas com alerta sonoro!`,
      });
      loadOrders();
    } finally {
      setRecallingId('');
    }
  };

  const handleBarcodeScan = async (e) => {
    e.preventDefault();
    const code = paidFilter.trim();
    if (!code || scanningBarcode) return;

    setScanningBarcode(true);
    setFeedback({ type: '', text: '' });
    try {
      const res = await fetch('/api/cashier/orders/scan', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ code }),
      });
      const body = await res.json().catch(() => ({}));
      if (!res.ok) {
        setFeedback({
          type: 'error',
          text: body.error || 'Não foi possível avançar o pedido pelo código informado.',
        });
        return;
      }

      setFeedback({
        type: 'success',
        text: body.message || `Pedido atualizado para ${body.status}.`,
      });
      setPaidFilter('');
      loadOrders();
    } finally {
      setScanningBarcode(false);
      setTimeout(() => barcodeInputRef.current?.focus(), 0);
    }
  };

  const normalizedFilter = passwordFilter.replace(/\D+/g, '');
  const filteredPending = (data.pendingCash || []).filter((o) => {
    if (!normalizedFilter) return true;
    const seqStr = String(o.requestNumber);
    const paddedStr = seqStr.padStart(3, '0');
    return seqStr.includes(normalizedFilter) || paddedStr.includes(normalizedFilter);
  });

  const paidSourceList = paidTab === 'delivered' ? data.deliveredToday || [] : data.activePaid || [];
  const normalizedPaidFilter = paidFilter.trim().toLowerCase();
  const filteredPaid = paidSourceList.filter((o) => {
    if (!normalizedPaidFilter) return true;
    const seqStr = String(o.requestNumber);
    const paddedStr = seqStr.padStart(3, '0');
    const barcodeStr = (o.barcode || '').toLowerCase();
    return (
      seqStr.includes(normalizedPaidFilter) ||
      paddedStr.includes(normalizedPaidFilter) ||
      barcodeStr.includes(normalizedPaidFilter)
    );
  });

  return (
    <div className="staff-shell">
      <StaffNav user={user} branding={branding} currentPath="/caixa" onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
      <main className="staff-main">
        {feedback.text && (
          <div className={feedback.type === 'error' ? 'form-error mb-16' : 'form-success mb-16'}>
            {feedback.text}
          </div>
        )}

        <div className="staff-two-col">
          <div className="staff-card">
            <h2>Aguardando Pagamento em Dinheiro</h2>
            <div className="cashier-search-row">
              <input
                type="text"
                placeholder="Buscar pedido pendente pela senha (ex.: 10, 013)..."
                value={passwordFilter}
                onChange={(e) => setPasswordFilter(e.target.value)}
              />
              {passwordFilter && (
                <button className="btn-secondary" onClick={() => setPasswordFilter('')}>
                  Limpar
                </button>
              )}
            </div>

            {filteredPending.length === 0 ? (
              <p className="hint-text">
                {passwordFilter
                  ? `Nenhum pedido pendente encontrado para a senha "${passwordFilter}".`
                  : 'Nenhum pedido pendente em dinheiro no momento.'}
              </p>
            ) : (
              filteredPending.map((o) => (
                <div key={o._id} className="cashier-order-card pending">
                  <div className="co-head">
                    <strong>Senha #{String(o.requestNumber).padStart(3, '0')}</strong>
                    <span className="co-price">Cobrar: {formatBRL(o.total)}</span>
                  </div>
                  <ul className="co-item-list">
                    {o.items.map((i, idx) => (
                      <li key={idx}>
                        <strong>
                          {i.quantity}x {i.name}
                        </strong>{' '}
                        {i.size ? `(${i.size})` : ''} — {formatBRL(i.subtotal)}
                        {i.flavors?.length > 0 && (
                          <span className="co-sub"> • Sabores: {i.flavors.map((f) => f.name).join(', ')}</span>
                        )}
                        {i.extras?.length > 0 && (
                          <span className="co-sub"> • Extras: {i.extras.map((e) => e.name).join(', ')}</span>
                        )}
                      </li>
                    ))}
                  </ul>
                  {o.customerCpf && <p className="co-cpf">CPF para NF: {o.customerCpf}</p>}
                  <div className="co-actions">
                    <button
                      className="btn-avail-on"
                      onClick={() => setConfirmModal({ type: 'confirm', order: o })}
                    >
                      Confirmar Pagamento em Dinheiro
                    </button>
                    <button
                      className="btn-danger-outline"
                      onClick={() => setConfirmModal({ type: 'cancel', order: o })}
                    >
                      Cancelar Pedido
                    </button>
                  </div>
                </div>
              ))
            )}
          </div>

          <div className="staff-card">
            <h2>Pedidos Pagos — Preparo, Entrega e Reimpressão</h2>

            <div className="subview-switcher compact">
              <button
                type="button"
                className={`subview-tab ${paidTab === 'active' ? 'active' : ''}`}
                onClick={() => setPaidTab('active')}
              >
                Em Preparo / Prontos <span className="subview-count">{(data.activePaid || []).length}</span>
              </button>
              <button
                type="button"
                className={`subview-tab ${paidTab === 'delivered' ? 'active' : ''}`}
                onClick={() => setPaidTab('delivered')}
              >
                Entregues Hoje <span className="subview-count">{(data.deliveredToday || []).length}</span>
              </button>
            </div>

            <form className="cashier-search-row" onSubmit={handleBarcodeScan}>
              <input
                ref={barcodeInputRef}
                type="text"
                autoComplete="off"
                placeholder="Leia o código de barras ou digite a senha e pressione Enter..."
                value={paidFilter}
                onChange={(e) => setPaidFilter(e.target.value)}
                disabled={scanningBarcode}
              />
              <button
                type="submit"
                className="btn-primary"
                disabled={!paidFilter.trim() || scanningBarcode}
              >
                {scanningBarcode ? 'Processando...' : 'Avançar (Enter)'}
              </button>
              {paidFilter && (
                <button type="button" className="btn-secondary" onClick={() => setPaidFilter('')}>
                  Limpar
                </button>
              )}
            </form>
            <p className="hint-text" style={{ marginTop: '-6px', marginBottom: '12px' }}>
              Leitor de código de barras (RF26): 1ª leitura avança <b>Em Preparo → Pronto</b> (chama no painel); 2ª leitura avança <b>Pronto → Entregue</b>.
            </p>

            {filteredPaid.length === 0 ? (
              <p className="hint-text">Nenhum pedido pago encontrado para este filtro.</p>
            ) : (
              filteredPaid.map((o) => (
                <div key={o._id} className="cashier-order-card">
                  <div className="co-head">
                    <strong>
                      Senha #{String(o.requestNumber).padStart(3, '0')}{' '}
                      <span
                        className={`status-tag ${
                          o.status === 'Pronto' ? 'ready' : o.status === 'Entregue' ? 'inactive' : 'prep'
                        }`}
                      >
                        {o.status}
                      </span>
                    </strong>
                    <span>
                      {formatBRL(o.total)} • {formatTime(o.createdAt)}
                    </span>
                  </div>
                  <p className="co-items">{o.items.map((i) => `${i.quantity}x ${i.name}`).join(' • ')}</p>
                  {o.barcode && <p className="hint-text" style={{ margin: '2px 0 6px' }}>Cód. Barras: <code>{o.barcode}</code></p>}
                  {o.customerCpf && <p className="co-cpf">CPF para NF: {o.customerCpf}</p>}
                  <div className="co-actions wrap">
                    {o.status !== 'Entregue' && (
                      <button className="btn-primary" onClick={() => postAction(`/api/cashier/orders/${o._id}/advance`)}>
                        {o.status === 'Em Preparo' ? 'Marcar Pronto e Chamar' : 'Confirmar Entrega (Baixa)'}
                      </button>
                    )}
                    {o.status === 'Pronto' && (
                      <button
                        type="button"
                        className="btn-secondary"
                        disabled={recallingId === o._id}
                        onClick={() => handleRecallOrder(o)}
                      >
                        {recallingId === o._id ? 'Rechamando...' : '🔊 Rechamar Senha'}
                      </button>
                    )}
                    <button
                      type="button"
                      className="btn-reprint"
                      disabled={reprintingKey === `${o._id}-customer`}
                      onClick={() => handleReprint(o, 'customer')}
                    >
                      🖨️ Reimprimir Cliente
                    </button>
                    <button
                      type="button"
                      className="btn-reprint"
                      disabled={reprintingKey === `${o._id}-kitchen`}
                      onClick={() => handleReprint(o, 'kitchen')}
                    >
                      🖨️ Reimprimir Cozinha
                    </button>
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      </main>

      {reprintPreview && (
        <div className="modal-backdrop" onClick={() => setReprintPreview(null)}>
          <div className="modal-box thermal-modal" onClick={(e) => e.stopPropagation()}>
            <button className="modal-close no-print" onClick={() => setReprintPreview(null)}>
              ✕
            </button>
            <div className="thermal-ticket">
              <div className="thermal-center">
                <strong>{reprintPreview.establishmentName}</strong>
                <div className="thermal-tag">{reprintPreview.title}</div>
                <div className="thermal-password">
                  SENHA #{String(reprintPreview.requestNumber).padStart(3, '0')}
                </div>
                <div className="thermal-date">
                  Pedido: {reprintPreview.createdAt ? new Date(reprintPreview.createdAt).toLocaleString('pt-BR') : '—'}
                </div>
              </div>

              <hr className="thermal-hr" />

              <ul className="thermal-items">
                {(reprintPreview.items || []).map((it, idx) => (
                  <li key={idx}>
                    <div className="thermal-item-row">
                      <span>
                        <strong>
                          {it.quantity}x {it.name}
                        </strong>{' '}
                        {it.size ? `(${it.size})` : ''}
                      </span>
                      {reprintPreview.type === 'customer' && <span>{formatBRL(it.subtotal)}</span>}
                    </div>
                    {it.flavors?.length > 0 && (
                      <div className="thermal-sub">Sabores: {it.flavors.join(', ')}</div>
                    )}
                    {it.extras?.length > 0 && (
                      <div className="thermal-sub">Adicionais: {it.extras.join(', ')}</div>
                    )}
                  </li>
                ))}
              </ul>

              <hr className="thermal-hr" />

              {reprintPreview.type === 'customer' ? (
                <div className="thermal-footer">
                  <div className="thermal-item-row">
                    <strong>TOTAL PAGO</strong>
                    <strong>{formatBRL(reprintPreview.total)}</strong>
                  </div>
                  <div>Forma de pagamento: {reprintPreview.paymentMethod}</div>
                  {reprintPreview.maskedCpf && <div>CPF: {reprintPreview.maskedCpf}</div>}
                  <div className="thermal-note">{reprintPreview.instructions}</div>
                </div>
              ) : (
                <div className="thermal-footer thermal-center">
                  <div className="thermal-barcode-label">CÓDIGO DE BARRAS DO PEDIDO</div>
                  <div className="thermal-barcode-bars">||||| |||| ||| ||||| |||| ||| |||||</div>
                  <div className="thermal-barcode-code">{reprintPreview.barcode}</div>
                </div>
              )}
            </div>

            <div className="step-actions no-print">
              <button type="button" className="btn-secondary" onClick={() => setReprintPreview(null)}>
                Fechar
              </button>
              <button type="button" className="btn-primary" onClick={() => window.print()}>
                Imprimir Agora
              </button>
            </div>
          </div>
        </div>
      )}

      {confirmModal && (() => {
        const isConfirm = confirmModal.type === 'confirm';
        const o = confirmModal.order;
        const ticket = `#${String(o.requestNumber).padStart(3, '0')}`;

        return (
          <div className="modal-backdrop" onClick={() => !processingModal && setConfirmModal(null)}>
            <div
              className={`modal-box confirm-cash-modal ${isConfirm ? 'confirm-type' : 'cancel-type'}`}
              onClick={(e) => e.stopPropagation()}
            >
              <button
                className="modal-close"
                disabled={processingModal}
                onClick={() => setConfirmModal(null)}
              >
                ✕
              </button>

              <div className={`confirm-modal-icon ${isConfirm ? 'ok' : 'danger'}`}>
                {isConfirm ? '💵' : '⚠️'}
              </div>

              <h3>
                {isConfirm
                  ? 'Confirmar Recebimento em Dinheiro?'
                  : 'Confirmar Cancelamento do Pedido?'}
              </h3>

              <p className="confirm-modal-lead">
                {isConfirm
                  ? `Confira atentamente se você recebeu o pagamento em dinheiro da Senha ${ticket} antes de liberar para a cozinha:`
                  : `Confira atentamente se o cliente realmente desistiu da Senha ${ticket} antes de cancelar:`}
              </p>

              <div className="confirm-order-box">
                <div className="co-head">
                  <strong>Senha {ticket}</strong>
                  <span className="co-price">{formatBRL(o.total)}</span>
                </div>
                <ul className="co-item-list">
                  {o.items.map((i, idx) => (
                    <li key={idx}>
                      <strong>
                        {i.quantity}x {i.name}
                      </strong>{' '}
                      {i.size ? `(${i.size})` : ''} — {formatBRL(i.subtotal)}
                      {i.flavors?.length > 0 && (
                        <span className="co-sub"> • Sabores: {i.flavors.map((f) => f.name).join(', ')}</span>
                      )}
                      {i.extras?.length > 0 && (
                        <span className="co-sub"> • Extras: {i.extras.map((e) => e.name).join(', ')}</span>
                      )}
                    </li>
                  ))}
                </ul>
              </div>

              <p className="confirm-irreversible">
                {isConfirm
                  ? 'Após confirmar, o pedido entra imediatamente em preparo na cozinha. Esta ação não pode ser desfeita.'
                  : 'Após cancelar, o pedido será descartado permanentemente. Esta ação não pode ser desfeita.'}
              </p>

              <div className="step-actions">
                <button
                  type="button"
                  className="btn-secondary"
                  disabled={processingModal}
                  onClick={() => setConfirmModal(null)}
                >
                  Voltar
                </button>
                <button
                  type="button"
                  className={isConfirm ? 'btn-confirm-solid' : 'btn-danger-solid'}
                  disabled={processingModal}
                  onClick={executeConfirmedCashAction}
                >
                  {processingModal
                    ? 'Processando...'
                    : isConfirm
                    ? `Sim, Confirmar ${formatBRL(o.total)}`
                    : `Sim, Cancelar Senha ${ticket}`}
                </button>
              </div>
            </div>
          </div>
        );
      })()}
    </div>
  );
}

// ==================== MÓDULO ROOT (SOMENTE ROOT) ====================
export function RootView({ user, branding, onBrandingUpdated, onUserUpdated, onNavigate, onLogout }) {
  const [diag, setDiag] = useState(null);
  const [form, setForm] = useState(null);
  const [savedMsg, setSavedMsg] = useState('');
  const [logoError, setLogoError] = useState('');
  const [uploadingLogo, setUploadingLogo] = useState(false);
  const [audioError, setAudioError] = useState('');
  const [uploadingAudio, setUploadingAudio] = useState(false);
  const [testingAudio, setTestingAudio] = useState(false);
  const [error, setError] = useState('');

  // Sub-aba do Módulo Root: settings | printing | logs
  const [rootTab, setRootTab] = useState('settings');
  const [routingForm, setRoutingForm] = useState({
    customerCoupon: { agentId: '', queueName: '' },
    kitchenTicket: { agentId: '', queueName: '' },
    cashierReprint: { agentId: '', queueName: '' },
  });
  const [routingMsg, setRoutingMsg] = useState({ type: '', text: '' });
  const [savingRouting, setSavingRouting] = useState(false);

  // RF32: Gestão de agentes locais de impressão
  const [agentModalOpen, setAgentModalOpen] = useState(false);
  const [editingAgentId, setEditingAgentId] = useState(null);
  const [agentForm, setAgentForm] = useState({
    agentId: '',
    name: '',
    osType: 'linux_cups',
    paperWidthMm: 80,
    allowedIp: '',
    active: true,
  });
  const [savingAgent, setSavingAgent] = useState(false);
  const [revealedKey, setRevealedKey] = useState(null); // { agentId, apiKey }

  // RF33 / RF41 / RN09: Gestão de terminais (Totem, Painel de Senhas, KDS)
  const [terminalModalOpen, setTerminalModalOpen] = useState(false);
  const [editingTerminalId, setEditingTerminalId] = useState(null);
  const [terminalForm, setTerminalForm] = useState({
    name: '',
    scope: 'totem',
    allowedIp: '',
    active: true,
  });
  const [savingTerminal, setSavingTerminal] = useState(false);
  const [terminalMsg, setTerminalMsg] = useState({ type: '', text: '' });
  const [revealedTerminalKey, setRevealedTerminalKey] = useState(null); // { name, scope, apiKey }

  const [logsData, setLogsData] = useState({ counts: null, logs: [] });
  const [logsLoading, setLogsLoading] = useState(false);
  const [logFilters, setLogFilters] = useState({
    category: '',
    level: '',
    startDate: '',
    endDate: '',
    q: '',
  });

  const loadRoot = useCallback(async () => {
    const res = await fetch('/api/root/diagnostics');
    if (res.status === 401) {
      onNavigate('/login');
      return;
    }
    if (res.status === 403) {
      setError('Acesso exclusivo ao perfil Root.');
      return;
    }
    const d = await res.json();
    setDiag(d);
    if (d.settings) {
      const kb = Number(d.settings.maxProductImageSizeKb || 2048);
      const isMb = kb >= 1024 && kb % 1024 === 0;
      const audioKb = Number(d.settings.maxAlertAudioSizeKb || 2048);
      const isAudioMb = audioKb >= 1024 && audioKb % 1024 === 0;
      setForm({
        establishmentName: d.settings.establishmentName || 'MGZ',
        logoUrl: d.settings.logoUrl || '/assets/images/logo-mgz.svg',
        totemWelcomePhrase:
          d.settings.totemWelcomePhrase || 'Monte seu pedido do seu jeito em poucos toques!',
        totemLogoSizePx: Number(d.settings.totemLogoSizePx || 120),
        alertSoundUrl: d.settings.alertSoundUrl || '',
        maxAudioValue: isAudioMb ? audioKb / 1024 : audioKb,
        maxAudioUnit: isAudioMb ? 'MB' : 'KB',
        kdsAlertSoundEnabled: d.settings.kdsAlertSoundEnabled !== false,
        kitchenOutputMode: d.settings.kitchenOutputMode,
        cpfEnabled: Boolean(d.settings.cpfEnabled),
        inactivityTimeoutSeconds: d.settings.inactivityTimeoutSeconds,
        panelReadyDisplayMinutes: d.settings.panelReadyDisplayMinutes,
        maxImageValue: isMb ? kb / 1024 : kb,
        maxImageUnit: isMb ? 'MB' : 'KB',
      });
      const pr = d.settings.printRouting || {};
      setRoutingForm({
        customerCoupon: {
          agentId: pr.customerCoupon?.agentId || '',
          queueName: pr.customerCoupon?.queueName || '',
        },
        kitchenTicket: {
          agentId: pr.kitchenTicket?.agentId || '',
          queueName: pr.kitchenTicket?.queueName || '',
        },
        cashierReprint: {
          agentId: pr.cashierReprint?.agentId || '',
          queueName: pr.cashierReprint?.queueName || '',
        },
      });
    }
  }, [onNavigate]);

  useEffect(() => {
    loadRoot();
  }, [loadRoot]);

  const loadLogs = useCallback(async () => {
    setLogsLoading(true);
    try {
      const params = new URLSearchParams();
      if (logFilters.category) params.set('category', logFilters.category);
      if (logFilters.level) params.set('level', logFilters.level);
      if (logFilters.startDate) params.set('startDate', logFilters.startDate);
      if (logFilters.endDate) params.set('endDate', logFilters.endDate);
      if (logFilters.q.trim()) params.set('q', logFilters.q.trim());
      const qs = params.toString();
      const res = await fetch(qs ? `/api/root/logs?${qs}` : '/api/root/logs');
      if (res.ok) {
        setLogsData(await res.json());
      }
    } finally {
      setLogsLoading(false);
    }
  }, [logFilters]);

  useEffect(() => {
    loadLogs();
  }, [loadLogs]);

  // Atualização periódica em tempo real dos agentes/heartbeats na aba de impressoras
  useEffect(() => {
    if (rootTab !== 'printing') return;
    const id = setInterval(() => {
      loadRoot();
    }, 10000);
    return () => clearInterval(id);
  }, [rootTab, loadRoot]);

  const openCreateAgentModal = () => {
    setEditingAgentId(null);
    setRoutingMsg({ type: '', text: '' });
    setAgentForm({
      agentId: '',
      name: '',
      osType: 'linux_cups',
      paperWidthMm: 80,
      allowedIp: '',
      active: true,
    });
    setAgentModalOpen(true);
  };

  const openEditAgentModal = (ag) => {
    setEditingAgentId(ag._id);
    setRoutingMsg({ type: '', text: '' });
    setAgentForm({
      agentId: ag.agentId || '',
      name: ag.name || '',
      osType: ag.osType || 'linux_cups',
      paperWidthMm: Number(ag.paperWidthMm || 80),
      allowedIp: ag.allowedIp || '',
      active: Boolean(ag.active),
    });
    setAgentModalOpen(true);
  };

  const handleSaveAgent = async (e) => {
    e.preventDefault();
    setSavingAgent(true);
    setRoutingMsg({ type: '', text: '' });
    try {
      const url = editingAgentId
        ? `/api/root/print-agents/${editingAgentId}`
        : '/api/root/print-agents';
      const method = editingAgentId ? 'PUT' : 'POST';
      const res = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(agentForm),
      });
      const data = await res.json();
      if (!res.ok) {
        setRoutingMsg({ type: 'error', text: data.error || 'Erro ao salvar agente de impressão.' });
        return;
      }
      setAgentModalOpen(false);
      if (data.apiKey) {
        setRevealedKey({ agentId: data.agent?.agentId || agentForm.agentId, apiKey: data.apiKey });
      }
      setRoutingMsg({
        type: 'success',
        text: editingAgentId
          ? 'Agente de impressão atualizado com sucesso!'
          : 'Agente cadastrado! Copie a API Key exibida abaixo para configurar o terminal.',
      });
      loadRoot();
    } finally {
      setSavingAgent(false);
    }
  };

  const handleRotateAgentKey = async (ag) => {
    if (!window.confirm(`Deseja rotacionar a API Key do agente "${ag.agentId}"? A chave anterior deixará de funcionar imediatamente.`)) {
      return;
    }
    setRoutingMsg({ type: '', text: '' });
    const res = await fetch(`/api/root/print-agents/${ag._id}/rotate-key`, { method: 'POST' });
    const data = await res.json();
    if (!res.ok) {
      setRoutingMsg({ type: 'error', text: data.error || 'Falha ao rotacionar API Key.' });
      return;
    }
    setRevealedKey({ agentId: data.agentId, apiKey: data.apiKey });
    setRoutingMsg({ type: 'success', text: `Nova API Key gerada para "${data.agentId}".` });
  };

  const categoryLogLabel = (cat) => {
    const map = {
      integration_tef_pix: 'TEF / PIX',
      integration_print: 'Impressora Térmica',
      sync_redis: 'Cache Redis',
      sync_elasticsearch: 'Elasticsearch',
      application_error: 'Erro Aplicação',
      audit: 'Auditoria',
    };
    return map[cat] || cat;
  };

  const activePrintAgents = (diag?.printAgents || []).filter((a) => a.active);
  const activeTerminals = (diag?.terminals || []).filter((t) => Boolean(t.active));

  const terminalScopeLabel = (scope) => {
    if (scope === 'totem') return 'Totem de Autoatendimento';
    if (scope === 'painel_senhas' || scope === 'password_panel') return 'Painel de Senhas';
    if (scope === 'kds' || scope === 'kitchen_kds') return 'Tela da Cozinha (KDS)';
    return scope || '—';
  };

  const openCreateTerminalModal = () => {
    setEditingTerminalId(null);
    setTerminalMsg({ type: '', text: '' });
    setTerminalForm({
      name: '',
      scope: 'totem',
      allowedIp: '',
      active: true,
    });
    setTerminalModalOpen(true);
  };

  const openEditTerminalModal = (term) => {
    setEditingTerminalId(term._id);
    setTerminalMsg({ type: '', text: '' });
    setTerminalForm({
      name: term.name || '',
      scope: term.scope || term.type || 'totem',
      allowedIp: term.allowedIp || '',
      active: Boolean(term.active),
    });
    setTerminalModalOpen(true);
  };

  const handleSaveTerminal = async (e) => {
    e.preventDefault();
    setSavingTerminal(true);
    setTerminalMsg({ type: '', text: '' });
    try {
      const url = editingTerminalId ? `/api/root/terminals/${editingTerminalId}` : '/api/root/terminals';
      const method = editingTerminalId ? 'PUT' : 'POST';
      const res = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(terminalForm),
      });
      const data = await res.json();
      if (!res.ok) {
        setTerminalMsg({ type: 'error', text: data.error || 'Erro ao salvar terminal.' });
        return;
      }
      setTerminalModalOpen(false);
      if (data.apiKey) {
        setRevealedTerminalKey({
          name: data.terminal?.name || terminalForm.name,
          scope: data.terminal?.scope || terminalForm.scope,
          apiKey: data.apiKey,
        });
      }
      setTerminalMsg({
        type: 'success',
        text: editingTerminalId ? 'Terminal atualizado com sucesso.' : 'Terminal cadastrado e chave gerada com sucesso.',
      });
      loadRoot();
    } finally {
      setSavingTerminal(false);
    }
  };

  const handleRotateTerminalKey = async (term) => {
    if (!window.confirm(`Rotacionar a chave do terminal "${term.name}"? A chave anterior será bloqueada imediatamente.`)) {
      return;
    }
    setTerminalMsg({ type: '', text: '' });
    const res = await fetch(`/api/root/terminals/${term._id}/rotate-key`, { method: 'POST' });
    const data = await res.json();
    if (!res.ok) {
      setTerminalMsg({ type: 'error', text: data.error || 'Falha ao rotacionar chave do terminal.' });
      return;
    }
    setRevealedTerminalKey({ name: data.name || term.name, scope: data.scope || term.scope, apiKey: data.apiKey });
    setTerminalMsg({
      type: 'success',
      text: `Nova chave gerada para "${term.name}". Dispositivos com a chave anterior foram desconectados.`,
    });
    loadRoot();
  };

  const handleToggleTerminalActive = async (term) => {
    const nextActive = !term.active;
    if (!nextActive && !window.confirm(`Revogar acesso do terminal "${term.name}"? O dispositivo será bloqueado imediatamente.`)) {
      return;
    }
    setTerminalMsg({ type: '', text: '' });
    const res = await fetch(`/api/root/terminals/${term._id}`, {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ active: nextActive }),
    });
    const data = await res.json();
    if (!res.ok) {
      setTerminalMsg({ type: 'error', text: data.error || 'Erro ao alterar status do terminal.' });
      return;
    }
    setTerminalMsg({
      type: 'success',
      text: nextActive ? `Terminal "${term.name}" reativado.` : `Acesso do terminal "${term.name}" revogado imediatamente.`,
    });
    loadRoot();
  };

  const handleDeleteTerminal = async (term) => {
    if (!window.confirm(`Excluir permanentemente o terminal "${term.name}"?`)) return;
    setTerminalMsg({ type: '', text: '' });
    const res = await fetch(`/api/root/terminals/${term._id}`, { method: 'DELETE' });
    const data = await res.json();
    if (!res.ok) {
      setTerminalMsg({ type: 'error', text: data.error || 'Erro ao excluir terminal.' });
      return;
    }
    setTerminalMsg({ type: 'success', text: `Terminal "${term.name}" excluído permanentemente.` });
    loadRoot();
  };
  const queuesForAgent = (agentId) => {
    const ag = activePrintAgents.find((a) => a.agentId === agentId);
    return ag?.queues || [];
  };

  const handleRoutingAgentChange = (purposeKey, newAgentId) => {
    const firstQueue = newAgentId ? queuesForAgent(newAgentId)[0]?.queueName || '' : '';
    setRoutingForm((prev) => ({
      ...prev,
      [purposeKey]: { agentId: newAgentId, queueName: firstQueue },
    }));
  };

  const handleRoutingQueueChange = (purposeKey, newQueueName) => {
    setRoutingForm((prev) => ({
      ...prev,
      [purposeKey]: { ...prev[purposeKey], queueName: newQueueName },
    }));
  };

  const handleSavePrintRouting = async (e) => {
    e.preventDefault();
    setSavingRouting(true);
    setRoutingMsg({ type: '', text: '' });
    try {
      const payload = {
        customerCoupon: routingForm.customerCoupon,
        kitchenTicket:
          routingForm.kitchenTicket.agentId && routingForm.kitchenTicket.queueName
            ? routingForm.kitchenTicket
            : null,
        cashierReprint: routingForm.cashierReprint,
      };
      const res = await fetch('/api/root/print-routing', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      if (!res.ok) {
        setRoutingMsg({ type: 'error', text: data.error || 'Erro ao salvar roteamento de impressão.' });
        return;
      }
      setRoutingMsg({ type: 'success', text: 'Roteamento de destinos de impressão salvo com sucesso!' });
      loadRoot();
    } finally {
      setSavingRouting(false);
    }
  };

  const handleTestPrint = async (purposeLabel, target) => {
    if (!target?.agentId || !target?.queueName) return;
    setRoutingMsg({ type: '', text: '' });
    const res = await fetch('/api/root/print-test', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        purposeLabel,
        agentId: target.agentId,
        queueName: target.queueName,
      }),
    });
    const data = await res.json();
    if (!res.ok) {
      setRoutingMsg({ type: 'error', text: data.error || 'Falha ao enviar teste de impressão.' });
      return;
    }
    setRoutingMsg({ type: 'success', text: data.message || 'Teste de impressão enviado!' });
  };

  const handleLogoUpload = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;

    setLogoError('');
    setSavedMsg('');
    setUploadingLogo(true);
    try {
      const fd = new FormData();
      fd.append('logo', file);
      const res = await fetch('/api/root/upload-logo', {
        method: 'POST',
        body: fd,
      });
      const data = await res.json();
      if (!res.ok) {
        setLogoError(data.error || 'Falha ao enviar o logotipo.');
        return;
      }
      setForm((prev) => (prev ? { ...prev, logoUrl: data.logoUrl } : prev));
      if (onBrandingUpdated) {
        onBrandingUpdated((prev) => ({
          ...prev,
          logoUrl: data.logoUrl,
          establishmentName: form?.establishmentName || prev.establishmentName,
        }));
      }
      setSavedMsg('Logotipo atualizado na tela inicial, painel de senhas e cabeçalho de todos os perfis!');
      loadRoot();
    } catch {
      setLogoError('Erro de conexão ao enviar o logotipo.');
    } finally {
      setUploadingLogo(false);
    }
  };

  const computeMaxAlertAudioSizeKb = (f) => {
    const raw =
      f.maxAudioUnit === 'MB'
        ? Math.round(Number(f.maxAudioValue || 2) * 1024)
        : Math.round(Number(f.maxAudioValue || 500));
    return Math.max(100, Math.min(40960, raw));
  };

  const formatKbLabel = (kb) => (kb >= 1024 && kb % 1024 === 0 ? `${kb / 1024} MB` : `${kb} KB`);

  const handleAlertAudioUpload = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file || !form) return;

    setAudioError('');
    setSavedMsg('');

    const limitKb = computeMaxAlertAudioSizeKb(form);
    const limitLabel = formatKbLabel(limitKb);
    if (file.size > limitKb * 1024) {
      setAudioError(`O arquivo de áudio excede o limite configurado de ${limitLabel}.`);
      return;
    }

    setUploadingAudio(true);
    try {
      // Garante que o limite configurado no formulário já esteja salvo no servidor antes do upload
      const serverLimitKb = Number(diag?.settings?.maxAlertAudioSizeKb || 2048);
      if (limitKb !== serverLimitKb) {
        const maxProductImageSizeKb =
          form.maxImageUnit === 'MB'
            ? Math.round(Number(form.maxImageValue || 2) * 1024)
            : Math.round(Number(form.maxImageValue || 500));
        await fetch('/api/root/settings', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            establishmentName: form.establishmentName,
            logoUrl: form.logoUrl,
            totemWelcomePhrase: form.totemWelcomePhrase,
            totemLogoSizePx: Number(form.totemLogoSizePx || 120),
            kitchenOutputMode: form.kitchenOutputMode,
            cpfEnabled: form.cpfEnabled,
            inactivityTimeoutSeconds: form.inactivityTimeoutSeconds,
            panelReadyDisplayMinutes: form.panelReadyDisplayMinutes,
            maxProductImageSizeKb,
            maxAlertAudioSizeKb: limitKb,
            kdsAlertSoundEnabled: Boolean(form.kdsAlertSoundEnabled),
          }),
        });
      }

      const fd = new FormData();
      fd.append('audio', file);
      const res = await fetch('/api/root/upload-alert-audio', {
        method: 'POST',
        body: fd,
      });
      const data = await res.json();
      if (!res.ok) {
        setAudioError(data.error || 'Falha ao enviar o arquivo de áudio.');
        return;
      }
      setForm((prev) => (prev ? { ...prev, alertSoundUrl: data.alertSoundUrl } : prev));
      setSavedMsg('Áudio personalizado de alerta atualizado com sucesso!');
      loadRoot();
    } catch {
      setAudioError('Erro de conexão ao enviar o arquivo de áudio.');
    } finally {
      setUploadingAudio(false);
    }
  };

  const handleRestoreDefaultAudio = async () => {
    setAudioError('');
    setSavedMsg('');
    const res = await fetch('/api/root/reset-alert-audio', { method: 'POST' });
    if (res.ok) {
      setForm((prev) => (prev ? { ...prev, alertSoundUrl: '' } : prev));
      setSavedMsg('Alerta sonoro restaurado para o sinal padrão embutido!');
      loadRoot();
    }
  };

  const handleTestAlertAudio = async () => {
    setAudioError('');
    setTestingAudio(true);
    try {
      await unlockAudio();
      const result = await playAlertSound(form?.alertSoundUrl || '');
      if (!result.ok) {
        setAudioError('O navegador bloqueou a reprodução do áudio. Verifique as permissões de som da aba.');
      }
    } finally {
      setTestingAudio(false);
    }
  };

  const handleRestoreDefaultLogo = async () => {
    if (!form) return;
    setLogoError('');
    setSavedMsg('');
    const defaultLogo = '/assets/images/logo-mgz.svg';
    const maxProductImageSizeKb =
      form.maxImageUnit === 'MB'
        ? Math.round(Number(form.maxImageValue || 2) * 1024)
        : Math.round(Number(form.maxImageValue || 500));
    const maxAlertAudioSizeKb = computeMaxAlertAudioSizeKb(form);

    const res = await fetch('/api/root/settings', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        establishmentName: form.establishmentName,
        logoUrl: defaultLogo,
        totemWelcomePhrase: form.totemWelcomePhrase,
        totemLogoSizePx: Number(form.totemLogoSizePx || 120),
        kitchenOutputMode: form.kitchenOutputMode,
        cpfEnabled: form.cpfEnabled,
        inactivityTimeoutSeconds: form.inactivityTimeoutSeconds,
        panelReadyDisplayMinutes: form.panelReadyDisplayMinutes,
        maxProductImageSizeKb,
        maxAlertAudioSizeKb,
        kdsAlertSoundEnabled: Boolean(form.kdsAlertSoundEnabled),
      }),
    });
    if (res.ok) {
      setForm((prev) => ({ ...prev, logoUrl: defaultLogo }));
      if (onBrandingUpdated) {
        onBrandingUpdated((prev) => ({ ...prev, logoUrl: defaultLogo }));
      }
      setSavedMsg('Logotipo padrão restaurado com sucesso!');
      loadRoot();
    }
  };

  const saveSettings = async (e) => {
    e.preventDefault();
    setSavedMsg('');
    setLogoError('');
    setAudioError('');
    const maxProductImageSizeKb =
      form.maxImageUnit === 'MB'
        ? Math.round(Number(form.maxImageValue || 2) * 1024)
        : Math.round(Number(form.maxImageValue || 500));
    const maxAlertAudioSizeKb = computeMaxAlertAudioSizeKb(form);

    const res = await fetch('/api/root/settings', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        establishmentName: form.establishmentName,
        logoUrl: form.logoUrl,
        totemWelcomePhrase: form.totemWelcomePhrase,
        totemLogoSizePx: Math.max(64, Math.min(280, Number(form.totemLogoSizePx || 120))),
        kitchenOutputMode: form.kitchenOutputMode,
        cpfEnabled: form.cpfEnabled,
        inactivityTimeoutSeconds: form.inactivityTimeoutSeconds,
        panelReadyDisplayMinutes: form.panelReadyDisplayMinutes,
        maxProductImageSizeKb,
        maxAlertAudioSizeKb,
        kdsAlertSoundEnabled: Boolean(form.kdsAlertSoundEnabled),
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      setLogoError(data.error || 'Erro ao salvar parâmetros.');
      return;
    }
    if (onBrandingUpdated) {
      onBrandingUpdated({
        establishmentName: data.settings?.establishmentName || form.establishmentName,
        logoUrl: data.settings?.logoUrl || form.logoUrl,
        totemWelcomePhrase: data.settings?.totemWelcomePhrase || form.totemWelcomePhrase,
        totemLogoSizePx: data.settings?.totemLogoSizePx || Number(form.totemLogoSizePx || 120),
      });
    }
    setSavedMsg('Configurações salvas com sucesso!');
    loadRoot();
  };

  if (error) {
    return (
      <div className="staff-shell">
        <StaffNav user={user} branding={branding} currentPath="/root" onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
        <div className="staff-main">
          <div className="form-error">{error}</div>
        </div>
      </div>
    );
  }

  return (
    <div className="staff-shell">
      <StaffNav user={user} branding={branding} currentPath="/root" onNavigate={onNavigate} onLogout={onLogout} onUserUpdated={onUserUpdated} />
      <main className="staff-main">
        <h2>Módulo Root — Configuração Técnica e Diagnóstico</h2>

        <div className="subview-switcher">
          <button
            type="button"
            className={`subview-tab ${rootTab === 'settings' ? 'active' : ''}`}
            onClick={() => setRootTab('settings')}
          >
            Configurações e Serviços
          </button>
          <button
            type="button"
            className={`subview-tab ${rootTab === 'terminals' ? 'active' : ''}`}
            onClick={() => {
              setRootTab('terminals');
              setTerminalMsg({ type: '', text: '' });
              loadRoot();
            }}
          >
            Terminais (Totem / KDS / Painel)
            <span className="subview-count">{activeTerminals.length}</span>
          </button>
          <button
            type="button"
            className={`subview-tab ${rootTab === 'printing' ? 'active' : ''}`}
            onClick={() => {
              setRootTab('printing');
              setRoutingMsg({ type: '', text: '' });
              loadRoot();
            }}
          >
            Impressoras e Roteamento
            <span className="subview-count">{activePrintAgents.length}</span>
          </button>
          <button
            type="button"
            className={`subview-tab ${rootTab === 'logs' ? 'active' : ''}`}
            onClick={() => {
              setRootTab('logs');
              loadLogs();
            }}
          >
            Logs de Integração e Diagnóstico
            {logsData.counts && (
              <span className="subview-count">
                {(logsData.counts.errors || 0) + (logsData.counts.warnings || 0)} alertas
              </span>
            )}
          </button>
        </div>

        {rootTab === 'settings' && (
          <>
            <div className="kpi-grid">
              {diag?.services &&
                Object.entries(diag.services).map(([name, info]) => (
                  <div key={name} className="kpi-card">
                    <span>Serviço: {name.toUpperCase()}</span>
                    <strong className={info.ok ? 'text-ok' : 'text-err'}>
                      {info.ok ? 'ONLINE' : 'OFFLINE'}
                    </strong>
                  </div>
                ))}
            </div>

            <div className="staff-two-col">
          {form && (
            <form className="staff-card auth-form" onSubmit={saveSettings}>
              <h3>Identidade Visual e Parâmetros Operacionais</h3>

              <div className="upload-field-group">
                <span className="upload-field-label">Logotipo do Estabelecimento (Totem, Painel e Cabeçalho)</span>
                <div className="upload-box">
                  <img
                    src={form.logoUrl || '/assets/images/logo-mgz.svg'}
                    alt="Logotipo atual"
                    className="logo-upload-preview"
                  />
                  <div className="upload-controls">
                    <label className="upload-btn-label">
                      <input
                        type="file"
                        accept="image/jpeg,image/png,image/webp,image/gif,image/svg+xml"
                        onChange={handleLogoUpload}
                        disabled={uploadingLogo}
                      />
                      {uploadingLogo ? 'Enviando logotipo...' : 'Enviar nova logo'}
                    </label>
                    {form.logoUrl && form.logoUrl !== '/assets/images/logo-mgz.svg' && (
                      <button
                        type="button"
                        className="btn-ghost"
                        onClick={handleRestoreDefaultLogo}
                      >
                        Restaurar logo padrão
                      </button>
                    )}
                    <span className="upload-formats-hint">
                      Formatos aceitos: JPG, PNG, WEBP, GIF ou SVG (até 5 MB). Atualiza automaticamente o Totem, Painel de Senhas e Cabeçalho de todos os perfis.
                    </span>
                  </div>
                </div>
                {logoError && <div className="form-error">{logoError}</div>}
              </div>

              <label>
                Nome do Estabelecimento
                <input
                  type="text"
                  value={form.establishmentName}
                  onChange={(e) => setForm({ ...form, establishmentName: e.target.value })}
                />
              </label>

              <label>
                Frase Inicial do Totem ({(form.totemWelcomePhrase || '').length}/160)
                <input
                  type="text"
                  maxLength={160}
                  value={form.totemWelcomePhrase || ''}
                  onChange={(e) => setForm({ ...form, totemWelcomePhrase: e.target.value })}
                  placeholder="Monte seu pedido do seu jeito em poucos toques!"
                />
              </label>

              <div className="root-size-group">
                <span className="upload-field-label">
                  Tamanho da Logo na Tela Inicial do Totem ({form.totemLogoSizePx || 120} px — faixa: 64 a 280 px)
                </span>
                <div className="root-size-inputs">
                  <input
                    type="number"
                    min="64"
                    max="280"
                    value={form.totemLogoSizePx ?? 120}
                    onChange={(e) => setForm({ ...form, totemLogoSizePx: Number(e.target.value) })}
                  />
                  <span className="hint-text" style={{ alignSelf: 'center' }}>
                    px
                  </span>
                </div>
                <div className="root-size-presets">
                  {[
                    { label: 'Pequena (88 px)', val: 88 },
                    { label: 'Média (120 px)', val: 120 },
                    { label: 'Grande (180 px)', val: 180 },
                    { label: 'Extra (240 px)', val: 240 },
                  ].map((p) => (
                    <button
                      type="button"
                      key={p.val}
                      className={`filter-chip ${Number(form.totemLogoSizePx) === p.val ? 'active' : ''}`}
                      onClick={() => setForm({ ...form, totemLogoSizePx: p.val })}
                    >
                      {p.label}
                    </button>
                  ))}
                </div>
              </div>

              <div className="upload-field-group">
                <span className="upload-field-label">Áudio Personalizado de Alerta Sonoro (Painel de Senhas / KDS)</span>
                <div className="upload-box">
                  <div className="upload-controls">
                    <div className="audio-status-row">
                      <span className={`log-level ${form.alertSoundUrl ? 'level-info' : 'level-warn'}`}>
                        {form.alertSoundUrl ? 'PERSONALIZADO' : 'SOM PADRÃO'}
                      </span>
                      <span className="hint-text">
                        {form.alertSoundUrl ? form.alertSoundUrl.split('/').pop() : 'Sinal sonoro padrão embutido'}
                      </span>
                    </div>
                    <div className="co-actions wrap">
                      <label className="upload-btn-label">
                        <input
                          type="file"
                          accept="audio/mpeg,audio/mp3,audio/wav,audio/x-wav,audio/ogg,.mp3,.wav,.ogg"
                          onChange={handleAlertAudioUpload}
                          disabled={uploadingAudio}
                        />
                        {uploadingAudio ? 'Enviando áudio...' : 'Enviar áudio personalizado'}
                      </label>
                      <button
                        type="button"
                        className="btn-secondary"
                        disabled={testingAudio}
                        onClick={handleTestAlertAudio}
                      >
                        {testingAudio ? 'Reproduzindo...' : '🔊 Testar Áudio'}
                      </button>
                      {form.alertSoundUrl && (
                        <button type="button" className="btn-ghost" onClick={handleRestoreDefaultAudio}>
                          Restaurar som padrão
                        </button>
                      )}
                    </div>
                    <span className="upload-formats-hint">
                      Formatos aceitos: MP3, WAV ou OGG (limite atual: <strong>{formatKbLabel(computeMaxAlertAudioSizeKb(form))}</strong>). Em caso de falha, reproduz automaticamente o som padrão (RN16).
                    </span>
                  </div>
                </div>
                {audioError && <div className="form-error">{audioError}</div>}
              </div>

              <div className="root-size-group">
                <span className="upload-field-label">Tamanho Máximo de Upload de Áudio de Alerta</span>
                <div className="root-size-inputs">
                  <input
                    type="number"
                    min={form.maxAudioUnit === 'MB' ? 1 : 100}
                    max={form.maxAudioUnit === 'MB' ? 40 : 40960}
                    value={form.maxAudioValue ?? 2}
                    onChange={(e) => setForm({ ...form, maxAudioValue: Number(e.target.value) })}
                  />
                  <select
                    value={form.maxAudioUnit || 'MB'}
                    onChange={(e) => setForm({ ...form, maxAudioUnit: e.target.value })}
                  >
                    <option value="KB">KB</option>
                    <option value="MB">MB</option>
                  </select>
                </div>
                <div className="root-size-presets">
                  {[
                    { label: '500 KB', val: 500, unit: 'KB' },
                    { label: '1 MB', val: 1, unit: 'MB' },
                    { label: '2 MB', val: 2, unit: 'MB' },
                    { label: '5 MB', val: 5, unit: 'MB' },
                    { label: '10 MB', val: 10, unit: 'MB' },
                    { label: '20 MB', val: 20, unit: 'MB' },
                  ].map((p) => (
                    <button
                      type="button"
                      key={p.label}
                      className={`filter-chip ${
                        form.maxAudioValue === p.val && form.maxAudioUnit === p.unit ? 'active' : ''
                      }`}
                      onClick={() => setForm({ ...form, maxAudioValue: p.val, maxAudioUnit: p.unit })}
                    >
                      {p.label}
                    </button>
                  ))}
                </div>
              </div>

              <label className="checkbox-row">
                <input
                  type="checkbox"
                  checked={form.kdsAlertSoundEnabled !== false}
                  onChange={(e) => setForm({ ...form, kdsAlertSoundEnabled: e.target.checked })}
                />
                Reproduzir alerta sonoro na Tela da Cozinha (KDS) ao receber novos pedidos
              </label>
              <label>
                Modo de Operação da Cozinha
                <select
                  value={form.kitchenOutputMode}
                  onChange={(e) => setForm({ ...form, kitchenOutputMode: e.target.value })}
                >
                  <option value="Impressora Térmica">Impressora Térmica</option>
                  <option value="Tela da Cozinha (KDS)">Tela da Cozinha (KDS)</option>
                  <option value="Híbrido">Híbrido (Impressora + Tela KDS)</option>
                </select>
              </label>
              <label>
                Timeout de Inatividade Totem (segundos)
                <input
                  type="number"
                  min="15"
                  value={form.inactivityTimeoutSeconds}
                  onChange={(e) => setForm({ ...form, inactivityTimeoutSeconds: Number(e.target.value) })}
                />
              </label>

              <div className="root-size-group">
                <span className="upload-field-label">
                  Tempo de Exibição de Senha Pronta no Painel (minutos)
                </span>
                <input
                  type="number"
                  min="1"
                  max="120"
                  value={form.panelReadyDisplayMinutes ?? 5}
                  onChange={(e) =>
                    setForm({ ...form, panelReadyDisplayMinutes: Number(e.target.value) })
                  }
                />
                <div className="root-size-presets">
                  {[2, 5, 10, 15, 30].map((mins) => (
                    <button
                      type="button"
                      key={mins}
                      className={`filter-chip ${
                        Number(form.panelReadyDisplayMinutes ?? 5) === mins ? 'active' : ''
                      }`}
                      onClick={() => setForm({ ...form, panelReadyDisplayMinutes: mins })}
                    >
                      {mins} min
                    </button>
                  ))}
                </div>
                <span className="upload-formats-hint">
                  Após este tempo em status Pronto sem baixa manual ou rechamada, o pedido muda automaticamente para Entregue e sai do painel (RN08).
                </span>
              </div>

              <div className="root-size-group">
                <span className="upload-field-label">Tamanho Máximo de Upload de Imagem (Produtos)</span>
                <div className="root-size-inputs">
                  <input
                    type="number"
                    min="1"
                    max={form.maxImageUnit === 'MB' ? 40 : 40960}
                    value={form.maxImageValue}
                    onChange={(e) => setForm({ ...form, maxImageValue: Number(e.target.value) })}
                  />
                  <select
                    value={form.maxImageUnit}
                    onChange={(e) => setForm({ ...form, maxImageUnit: e.target.value })}
                  >
                    <option value="KB">KB</option>
                    <option value="MB">MB</option>
                  </select>
                </div>
                <div className="root-size-presets">
                  {[
                    { label: '100 KB', val: 100, unit: 'KB' },
                    { label: '500 KB', val: 500, unit: 'KB' },
                    { label: '1 MB', val: 1, unit: 'MB' },
                    { label: '2 MB', val: 2, unit: 'MB' },
                    { label: '5 MB', val: 5, unit: 'MB' },
                    { label: '10 MB', val: 10, unit: 'MB' },
                  ].map((p) => (
                    <button
                      type="button"
                      key={p.label}
                      className={`filter-chip ${
                        form.maxImageValue === p.val && form.maxImageUnit === p.unit ? 'active' : ''
                      }`}
                      onClick={() => setForm({ ...form, maxImageValue: p.val, maxImageUnit: p.unit })}
                    >
                      {p.label}
                    </button>
                  ))}
                </div>
              </div>

              <label className="checkbox-row">
                <input
                  type="checkbox"
                  checked={form.cpfEnabled}
                  onChange={(e) => setForm({ ...form, cpfEnabled: e.target.checked })}
                />
                Habilitar CPF opcional na nota no Totem
              </label>
              {savedMsg && <div className="form-success">{savedMsg}</div>}
              <button type="submit" className="btn-primary">
                Salvar Parâmetros
              </button>
            </form>
          )}

          <div className="staff-card">
            <h3>Coleções MongoDB (13 Coleções)</h3>
            <table>
              <thead>
                <tr>
                  <th>Coleção</th>
                  <th>Documentos</th>
                </tr>
              </thead>
              <tbody>
                {diag?.collections &&
                  Object.entries(diag.collections).map(([col, cnt]) => (
                    <tr key={col}>
                      <td>{col}</td>
                      <td>{cnt}</td>
                    </tr>
                  ))}
              </tbody>
            </table>
          </div>
        </div>
          </>
        )}

        {rootTab === 'terminals' && (
          <div className="staff-card">
            <div className="card-header-row">
              <div>
                <h3>Chaves e Pareamento de Terminais (RF33 / RF41 / RN09)</h3>
                <p className="hint-text">
                  Cadastre chaves com escopo restrito para autorizar cada Totem, Painel de Senhas ou Tela da Cozinha (KDS).
                  Ao revogar ou rotacionar uma chave, o dispositivo perde o acesso imediatamente e volta para a tela de ativação.
                </p>
              </div>
              <button type="button" className="btn-primary" onClick={openCreateTerminalModal}>
                + Cadastrar Terminal
              </button>
            </div>

            {terminalMsg.text && (
              <div className={terminalMsg.type === 'error' ? 'form-error mb-16' : 'form-success mb-16'}>
                {terminalMsg.text}
              </div>
            )}

            {revealedTerminalKey && (
              <div className="apikey-reveal-box">
                <div className="co-head">
                  <strong>
                    Chave gerada para {revealedTerminalKey.name} ({terminalScopeLabel(revealedTerminalKey.scope)})
                  </strong>
                  <button type="button" className="btn-ghost" onClick={() => setRevealedTerminalKey(null)}>
                    Fechar
                  </button>
                </div>
                <code className="apikey-code">{revealedTerminalKey.apiKey}</code>
                <div className="apikey-actions">
                  <button
                    type="button"
                    className="btn-secondary"
                    onClick={() => navigator.clipboard?.writeText(revealedTerminalKey.apiKey)}
                  >
                    Copiar Chave
                  </button>
                  <span className="hint-text">
                    Salve esta chave agora — por segurança (RN09) ela é armazenada com hash e não será exibida novamente.
                  </span>
                </div>
              </div>
            )}

            <div className="agents-list">
              {(diag?.terminals || []).map((term) => {
                const scopeVal = term.scope || term.type || 'totem';
                return (
                  <div key={term._id} className={`agent-card ${!term.active ? 'inactive-row' : ''}`}>
                    <div className="co-head">
                      <div>
                        <strong>{term.name}</strong>{' '}
                        <span className="chip-inline">{terminalScopeLabel(scopeVal)}</span>
                        {!term.active && <span className="status-tag inactive">Revogado</span>}
                      </div>
                      <span className={`log-level ${term.active ? 'level-info' : 'level-error'}`}>
                        {term.active ? 'ATIVO' : 'REVOGADO'}
                      </span>
                    </div>
                    <div className="agent-meta">
                      Escopo: <code>{scopeVal}</code>
                      {term.allowedIp ? ` • IP/Rede: ${term.allowedIp}` : ' • IP/Rede: Qualquer (LAN ou Público)'}
                      {' • '}Último uso:{' '}
                      {term.lastSeenAt
                        ? new Date(term.lastSeenAt).toLocaleString('pt-BR', {
                            day: '2-digit',
                            month: '2-digit',
                            hour: '2-digit',
                            minute: '2-digit',
                          })
                        : 'Ainda não ativado'}
                    </div>

                    <div className="co-actions wrap">
                      <button type="button" className="btn-secondary" onClick={() => openEditTerminalModal(term)}>
                        Editar
                      </button>
                      <button type="button" className="btn-reprint" onClick={() => handleRotateTerminalKey(term)}>
                        🔑 Rotacionar Chave
                      </button>
                      <button
                        type="button"
                        className={term.active ? 'btn-ghost' : 'btn-avail-on'}
                        onClick={() => handleToggleTerminalActive(term)}
                      >
                        {term.active ? 'Revogar Acesso' : 'Reativar'}
                      </button>
                      <button type="button" className="btn-danger-outline" onClick={() => handleDeleteTerminal(term)}>
                        Excluir
                      </button>
                    </div>
                  </div>
                );
              })}
              {(diag?.terminals || []).length === 0 && (
                <p className="hint-text">
                  Nenhum terminal autorizado ainda. Cadastre um terminal acima ou abra `/`, `/kds` ou `/painel` e use a aba &quot;Parear com Root&quot;.
                </p>
              )}
            </div>
          </div>
        )}

        {terminalModalOpen && (
          <div className="modal-backdrop" onClick={() => !savingTerminal && setTerminalModalOpen(false)}>
            <div className="modal-box" onClick={(e) => e.stopPropagation()}>
              <button
                className="modal-close"
                disabled={savingTerminal}
                onClick={() => setTerminalModalOpen(false)}
              >
                ✕
              </button>
              <h3>{editingTerminalId ? 'Editar Terminal' : 'Cadastrar Novo Terminal'}</h3>

              <form onSubmit={handleSaveTerminal} className="auth-form">
                <label>
                  Nome do Dispositivo / Terminal *
                  <input
                    type="text"
                    required
                    value={terminalForm.name}
                    onChange={(e) => setTerminalForm({ ...terminalForm, name: e.target.value })}
                    placeholder="Ex.: Totem Entrada 01, TV Salão, Tablet Cozinha"
                  />
                </label>

                <label>
                  Escopo / Tipo de Tela *
                  <select
                    required
                    value={terminalForm.scope}
                    onChange={(e) => setTerminalForm({ ...terminalForm, scope: e.target.value })}
                  >
                    <option value="totem">Totem de Autoatendimento (totem)</option>
                    <option value="painel_senhas">Painel de Senhas (painel_senhas)</option>
                    <option value="kds">Tela da Cozinha — KDS (kds)</option>
                  </select>
                </label>

                <label>
                  Restrição Opcional por IP / Faixa CIDR (separados por vírgula)
                  <input
                    type="text"
                    value={terminalForm.allowedIp}
                    onChange={(e) => setTerminalForm({ ...terminalForm, allowedIp: e.target.value })}
                    placeholder="Deixe vazio para qualquer IP, ou ex.: 192.168.1.0/24, 200.10.20.30"
                  />
                </label>

                <label className="checkbox-row">
                  <input
                    type="checkbox"
                    checked={terminalForm.active}
                    onChange={(e) => setTerminalForm({ ...terminalForm, active: e.target.checked })}
                  />
                  Terminal ativo (desmarcar revoga acesso imediatamente)
                </label>

                {terminalMsg.type === 'error' && <div className="form-error">{terminalMsg.text}</div>}

                <div className="step-actions">
                  <button
                    type="button"
                    className="btn-ghost"
                    disabled={savingTerminal}
                    onClick={() => setTerminalModalOpen(false)}
                  >
                    Cancelar
                  </button>
                  <button type="submit" className="btn-primary" disabled={savingTerminal}>
                    {savingTerminal ? 'Salvando...' : editingTerminalId ? 'Salvar Alterações' : 'Cadastrar e Gerar Chave'}
                  </button>
                </div>
              </form>
            </div>
          </div>
        )}

        {rootTab === 'printing' && (() => {
          const isKdsOnly = (diag?.settings?.kitchenOutputMode || form?.kitchenOutputMode) === 'Tela da Cozinha (KDS)';
          const destinations = [
            {
              key: 'customerCoupon',
              title: 'Cupom do Cliente',
              desc: 'Impresso automaticamente no totem após confirmação do pedido.',
              optional: false,
            },
            {
              key: 'kitchenTicket',
              title: 'Comanda de Preparo / Cozinha',
              desc: isKdsOnly
                ? 'Opcional — estabelecimento configurado para operar exclusivamente com Tela da Cozinha (KDS).'
                : 'Impresso na área de produção para pedidos pagos (ou após confirmação em dinheiro no caixa).',
              optional: isKdsOnly,
            },
            {
              key: 'cashierReprint',
              title: 'Reimpressão do Caixa',
              desc: 'Destino utilizado quando o caixa ou admin reimprime a 2ª via do cliente ou da cozinha.',
              optional: false,
            },
          ];

          return (
            <div className="staff-two-col">
              <form className="staff-card auth-form" onSubmit={handleSavePrintRouting}>
                <div>
                  <h3>Roteamento de Destinos de Impressão</h3>
                  <p className="hint-text">
                    Mapeie cada finalidade para qualquer agente local (Linux CUPS / Windows Print Spooler) ativo.
                    É permitido direcionar múltiplas finalidades para o mesmo computador e a mesma impressora física.
                  </p>
                  <div className="routing-mode-pill">
                    Modo atual da Cozinha:{' '}
                    <strong>{diag?.settings?.kitchenOutputMode || form?.kitchenOutputMode || 'Híbrido'}</strong>
                  </div>
                </div>

                {destinations.map((dest) => {
                  const current = routingForm[dest.key] || { agentId: '', queueName: '' };
                  const queues = queuesForAgent(current.agentId);
                  return (
                    <div key={dest.key} className="routing-dest-card">
                      <div className="routing-dest-head">
                        <div>
                          <strong>{dest.title}</strong>
                          {dest.optional && <span className="chip-inline">Opcional (Modo KDS)</span>}
                          <p className="routing-dest-desc">{dest.desc}</p>
                        </div>
                        <button
                          type="button"
                          className="btn-reprint"
                          disabled={!current.agentId || !current.queueName}
                          onClick={() => handleTestPrint(dest.title, current)}
                        >
                          🖨️ Testar
                        </button>
                      </div>

                      <div className="form-two-col">
                        <label>
                          Agente Local (Computador)
                          <select
                            required={!dest.optional}
                            value={current.agentId}
                            onChange={(e) => handleRoutingAgentChange(dest.key, e.target.value)}
                          >
                            <option value="">
                              {dest.optional ? 'Sem impressora (usar apenas Tela KDS)' : 'Selecione um agente...'}
                            </option>
                            {activePrintAgents.map((ag) => (
                              <option key={ag.agentId} value={ag.agentId}>
                                {ag.name} ({ag.agentId})
                              </option>
                            ))}
                          </select>
                        </label>

                        <label>
                          Fila de Impressão Local (CUPS / Spooler)
                          <select
                            required={!dest.optional && Boolean(current.agentId)}
                            disabled={!current.agentId}
                            value={current.queueName}
                            onChange={(e) => handleRoutingQueueChange(dest.key, e.target.value)}
                          >
                            <option value="">
                              {current.agentId ? 'Selecione a fila...' : '—'}
                            </option>
                            {queues.map((q) => (
                              <option key={q.queueName} value={q.queueName}>
                                {q.queueName} ({q.printerStatus})
                              </option>
                            ))}
                          </select>
                        </label>
                      </div>
                    </div>
                  );
                })}

                {routingMsg.text && (
                  <div className={routingMsg.type === 'error' ? 'form-error' : 'form-success'}>
                    {routingMsg.text}
                  </div>
                )}

                <button type="submit" className="btn-primary" disabled={savingRouting}>
                  {savingRouting ? 'Salvando Roteamento...' : 'Salvar Roteamento de Impressão'}
                </button>
              </form>

              <div className="staff-card">
                <div className="card-header-row">
                  <div>
                    <h3>Agentes Locais de Impressão</h3>
                    <p className="hint-text">
                      Gerencie agentes (agentId + API Key), largura do papel, filas CUPS/Spooler via heartbeat e status em tempo real.
                    </p>
                  </div>
                  <button type="button" className="btn-primary" onClick={openCreateAgentModal}>
                    + Cadastrar Agente
                  </button>
                </div>

                {revealedKey && (
                  <div className="apikey-reveal-box">
                    <div className="co-head">
                      <strong>API Key gerada para {revealedKey.agentId}</strong>
                      <button type="button" className="btn-ghost" onClick={() => setRevealedKey(null)}>
                        Fechar
                      </button>
                    </div>
                    <code className="apikey-code">{revealedKey.apiKey}</code>
                    <div className="apikey-actions">
                      <button
                        type="button"
                        className="btn-secondary"
                        onClick={() => navigator.clipboard?.writeText(revealedKey.apiKey)}
                      >
                        Copiar API Key
                      </button>
                      <span className="hint-text">
                        Salve esta chave agora — por segurança ela não será exibida novamente.
                      </span>
                    </div>
                  </div>
                )}

                <div className="agents-list">
                  {(diag?.printAgents || []).map((ag) => (
                    <div key={ag._id || ag.agentId} className={`agent-card ${!ag.active ? 'inactive-row' : ''}`}>
                      <div className="co-head">
                        <div>
                          <strong>{ag.name}</strong>
                          {!ag.active && <span className="status-tag inactive">Inativo</span>}
                        </div>
                        <span
                          className={`log-level ${
                            ag.status === 'Online'
                              ? 'level-info'
                              : ag.status === 'Sem Bobina'
                              ? 'level-warn'
                              : 'level-error'
                          }`}
                        >
                          {ag.status}
                        </span>
                      </div>
                      <div className="agent-meta">
                        <code>{ag.agentId}</code> •{' '}
                        {ag.osType === 'linux_cups' ? 'Linux (CUPS)' : 'Windows (Print Spooler)'} • Papel{' '}
                        <strong>{ag.paperWidthMm}mm</strong>
                        {ag.allowedIp ? ` • IP: ${ag.allowedIp}` : ''}
                        {' • '}Heartbeat:{' '}
                        {ag.lastHeartbeatAt
                          ? new Date(ag.lastHeartbeatAt).toLocaleString('pt-BR', {
                              day: '2-digit',
                              month: '2-digit',
                              hour: '2-digit',
                              minute: '2-digit',
                              second: '2-digit',
                            })
                          : 'Aguardando conexão'}
                      </div>

                      <div className="agent-queues">
                        {(ag.queues || []).length === 0 ? (
                          <span className="hint-text">Nenhuma fila reportada via heartbeat ainda.</span>
                        ) : (
                          (ag.queues || []).map((q) => (
                            <div key={q.queueName} className="agent-queue-chip">
                              <span>
                                🖨️ <b>{q.queueName}</b> ({q.printerStatus})
                              </span>
                              <button
                                type="button"
                                className="btn-tiny-test"
                                disabled={!ag.active}
                                onClick={() =>
                                  handleTestPrint(`Fila ${q.queueName}`, {
                                    agentId: ag.agentId,
                                    queueName: q.queueName,
                                  })
                                }
                              >
                                Testar
                              </button>
                            </div>
                          ))
                        )}
                      </div>

                      <div className="co-actions wrap">
                        <button type="button" className="btn-secondary" onClick={() => openEditAgentModal(ag)}>
                          Editar Agente / Papel
                        </button>
                        <button
                          type="button"
                          className="btn-reprint"
                          onClick={() => handleRotateAgentKey(ag)}
                        >
                          🔑 Rotacionar API Key
                        </button>
                      </div>
                    </div>
                  ))}
                  {(diag?.printAgents || []).length === 0 && (
                    <p className="hint-text">Nenhum agente local de impressão cadastrado.</p>
                  )}
                </div>
              </div>
            </div>
          );
        })()}

        {agentModalOpen && (
          <div className="modal-backdrop" onClick={() => !savingAgent && setAgentModalOpen(false)}>
            <div className="modal-box" onClick={(e) => e.stopPropagation()}>
              <button
                className="modal-close"
                disabled={savingAgent}
                onClick={() => setAgentModalOpen(false)}
              >
                ✕
              </button>
              <h3>{editingAgentId ? 'Editar Agente de Impressão' : 'Cadastrar Agente Local de Impressão'}</h3>

              <form onSubmit={handleSaveAgent} className="auth-form">
                <label>
                  Identificador do Agente (agentId) *
                  <input
                    type="text"
                    required
                    disabled={Boolean(editingAgentId)}
                    value={agentForm.agentId}
                    onChange={(e) => setAgentForm({ ...agentForm, agentId: e.target.value })}
                    placeholder="Ex.: agent-balcao-02"
                  />
                </label>

                <label>
                  Nome Descritivo do Terminal *
                  <input
                    type="text"
                    required
                    value={agentForm.name}
                    onChange={(e) => setAgentForm({ ...agentForm, name: e.target.value })}
                    placeholder="Ex.: Terminal Balcão Caixa 02"
                  />
                </label>

                <div className="form-two-col">
                  <label>
                    Gerenciador de Impressão *
                    <select
                      value={agentForm.osType}
                      onChange={(e) => setAgentForm({ ...agentForm, osType: e.target.value })}
                    >
                      <option value="linux_cups">Linux (CUPS)</option>
                      <option value="windows_spooler">Windows (Print Spooler)</option>
                    </select>
                  </label>

                  <label>
                    Largura do Papel Térmico *
                    <select
                      value={agentForm.paperWidthMm}
                      onChange={(e) => setAgentForm({ ...agentForm, paperWidthMm: Number(e.target.value) })}
                    >
                      <option value={80}>80 mm (Padrão)</option>
                      <option value={58}>58 mm (Compacto)</option>
                    </select>
                  </label>
                </div>

                <label>
                  IP Fixo Permitido na LAN (opcional)
                  <input
                    type="text"
                    value={agentForm.allowedIp}
                    onChange={(e) => setAgentForm({ ...agentForm, allowedIp: e.target.value })}
                    placeholder="Ex.: 192.168.1.60"
                  />
                </label>

                <label className="checkbox-row">
                  <input
                    type="checkbox"
                    checked={agentForm.active}
                    onChange={(e) => setAgentForm({ ...agentForm, active: e.target.checked })}
                  />
                  Agente ativo
                </label>

                {routingMsg.type === 'error' && <div className="form-error">{routingMsg.text}</div>}

                <div className="step-actions">
                  <button
                    type="button"
                    className="btn-ghost"
                    disabled={savingAgent}
                    onClick={() => setAgentModalOpen(false)}
                  >
                    Cancelar
                  </button>
                  <button type="submit" className="btn-primary" disabled={savingAgent}>
                    {savingAgent ? 'Salvando...' : editingAgentId ? 'Salvar Alterações' : 'Cadastrar e Gerar API Key'}
                  </button>
                </div>
              </form>
            </div>
          </div>
        )}

        {rootTab === 'logs' && (
          <>
            <div className="kpi-grid">
              <div className="kpi-card">
                <span>Total de Registros</span>
                <strong>{logsData.counts?.total ?? '—'}</strong>
              </div>
              <div className="kpi-card">
                <span>Falhas Críticas (ERROR)</span>
                <strong className="text-err">{logsData.counts?.errors ?? 0}</strong>
              </div>
              <div className="kpi-card">
                <span>Alertas (WARN)</span>
                <strong className="text-warn">{logsData.counts?.warnings ?? 0}</strong>
              </div>
              <div className="kpi-card">
                <span>Eventos TEF / PIX</span>
                <strong>{logsData.counts?.tefPix ?? 0}</strong>
              </div>
              <div className="kpi-card">
                <span>Eventos Impressoras</span>
                <strong>{logsData.counts?.print ?? 0}</strong>
              </div>
            </div>

            <section className="staff-card filter-panel">
              <div className="filter-presets">
                <span className="filter-group-label">Integração:</span>
                {[
                  { id: '', label: 'Todos' },
                  { id: 'integration_tef_pix', label: 'TEF / PIX' },
                  { id: 'integration_print', label: 'Impressoras Térmicas' },
                  { id: 'sync_elasticsearch', label: 'Elasticsearch' },
                  { id: 'sync_redis', label: 'Redis' },
                  { id: 'application_error', label: 'Erros Aplicação' },
                  { id: 'audit', label: 'Auditoria' },
                ].map((c) => (
                  <button
                    key={c.id || 'all'}
                    type="button"
                    className={`filter-chip ${logFilters.category === c.id ? 'active' : ''}`}
                    onClick={() => setLogFilters((prev) => ({ ...prev, category: c.id }))}
                  >
                    {c.label}
                  </button>
                ))}
                <button type="button" className="btn-secondary filter-clear-btn" onClick={loadLogs}>
                  Atualizar
                </button>
              </div>

              <div className="filter-controls-grid">
                <label>
                  Severidade
                  <select
                    value={logFilters.level}
                    onChange={(e) => setLogFilters((prev) => ({ ...prev, level: e.target.value }))}
                  >
                    <option value="">Todos os níveis</option>
                    <option value="ERROR">ERROR (Falhas)</option>
                    <option value="WARN">WARN (Alertas)</option>
                    <option value="INFO">INFO (Informativos)</option>
                  </select>
                </label>

                <label>
                  Data inicial
                  <input
                    type="date"
                    value={logFilters.startDate}
                    onChange={(e) => setLogFilters((prev) => ({ ...prev, startDate: e.target.value }))}
                  />
                </label>

                <label>
                  Data final
                  <input
                    type="date"
                    value={logFilters.endDate}
                    onChange={(e) => setLogFilters((prev) => ({ ...prev, endDate: e.target.value }))}
                  />
                </label>

                <label>
                  Buscar (evento, fila, código de erro)
                  <input
                    type="text"
                    placeholder="Ex.: TIMEOUT, ELGIN, PIX..."
                    value={logFilters.q}
                    onChange={(e) => setLogFilters((prev) => ({ ...prev, q: e.target.value }))}
                  />
                </label>
              </div>
            </section>

            <section className="staff-card">
              <div className="card-header-row">
                <div>
                  <h3>Logs Técnicos de Integração e Diagnóstico</h3>
                  <span className="hint-text">
                    Dados sensíveis (senhas, tokens, API Keys e CPF) são omitidos automaticamente.
                  </span>
                </div>
                {(logFilters.category || logFilters.level || logFilters.startDate || logFilters.endDate || logFilters.q) && (
                  <button
                    type="button"
                    className="btn-danger-outline"
                    onClick={() =>
                      setLogFilters({ category: '', level: '', startDate: '', endDate: '', q: '' })
                    }
                  >
                    Limpar filtros
                  </button>
                )}
              </div>

              {logsLoading ? (
                <p className="hint-text">Carregando logs...</p>
              ) : (logsData.logs || []).length === 0 ? (
                <p className="hint-text">Nenhum registro encontrado para os filtros aplicados.</p>
              ) : (
                <div className="table-scroll">
                  <table className="logs-table">
                    <thead>
                      <tr>
                        <th>Data/Hora</th>
                        <th>Nível</th>
                        <th>Categoria</th>
                        <th>Evento</th>
                        <th>Alvo</th>
                        <th>Detalhes Técnicos</th>
                      </tr>
                    </thead>
                    <tbody>
                      {logsData.logs.map((log) => (
                        <tr key={log._id}>
                          <td className="nowrap">
                            {log.createdAt
                              ? new Date(log.createdAt).toLocaleString('pt-BR', {
                                  day: '2-digit',
                                  month: '2-digit',
                                  year: 'numeric',
                                  hour: '2-digit',
                                  minute: '2-digit',
                                  second: '2-digit',
                                })
                              : '—'}
                          </td>
                          <td>
                            <span className={`log-level level-${(log.level || 'INFO').toLowerCase()}`}>
                              {log.level}
                            </span>
                          </td>
                          <td>
                            <span className={`log-cat cat-${log.category}`}>
                              {categoryLogLabel(log.category)}
                            </span>
                          </td>
                          <td>
                            <code className="log-action">{log.action}</code>
                          </td>
                          <td className="log-target">
                            {log.targetEntity || '—'}
                            {log.targetId ? ` (${log.targetId})` : ''}
                          </td>
                          <td>
                            {log.details && Object.keys(log.details).length > 0 ? (
                              <div className="log-details-list">
                                {Object.entries(log.details).map(([k, v]) => (
                                  <span key={k} className="log-detail-chip">
                                    <b>{k}:</b> {typeof v === 'object' ? JSON.stringify(v) : String(v)}
                                  </span>
                                ))}
                              </div>
                            ) : (
                              '—'
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          </>
        )}
      </main>
    </div>
  );
}

// ==================== TELA DA COZINHA — KDS (RF38-RF40, RF42, RNF09) ====================
export function KdsView({ branding, onNavigate }) {
  const [terminalAuth, setTerminalAuth] = useState('checking'); // checking | authorized | unauthorized
  const [terminalAuthError, setTerminalAuthError] = useState('');
  const [kds, setKds] = useState({
    kitchenOutputMode: 'Híbrido',
    alertSoundUrl: '',
    kdsAlertSoundEnabled: true,
    activeQueue: [],
    recentHistory: [],
  });
  const [nowMs, setNowMs] = useState(() => Date.now());
  const knownQueueIdsRef = useRef(null);

  useEffect(() => {
    const id = setInterval(() => setNowMs(Date.now()), 1000);
    return () => clearInterval(id);
  }, []);

  useEffect(() => {
    const handleUnlock = () => {
      unlockAudio();
    };
    window.addEventListener('pointerdown', handleUnlock, { once: true });
    window.addEventListener('keydown', handleUnlock, { once: true });
    return () => {
      window.removeEventListener('pointerdown', handleUnlock);
      window.removeEventListener('keydown', handleUnlock);
    };
  }, []);

  const loadKds = useCallback(async () => {
    const res = await fetch('/api/kds');
    if (res.status === 401 || res.status === 403) {
      const errData = await res.json().catch(() => ({}));
      setKds({
        kitchenOutputMode: 'Híbrido',
        alertSoundUrl: '',
        kdsAlertSoundEnabled: true,
        activeQueue: [],
        recentHistory: [],
      });
      knownQueueIdsRef.current = null;
      setTerminalAuthError(errData?.error || '');
      setTerminalAuth('unauthorized');
      return;
    }
    if (res.ok) {
      const data = await res.json();
      setTerminalAuth('authorized');
      setTerminalAuthError('');
      setKds(data);

      const currentIds = new Set((data.activeQueue || []).map((o) => o._id));
      if (knownQueueIdsRef.current !== null) {
        let hasNewOrder = false;
        for (const id of currentIds) {
          if (!knownQueueIdsRef.current.has(id)) {
            hasNewOrder = true;
            break;
          }
        }
        if (hasNewOrder && data.kdsAlertSoundEnabled !== false) {
          await playAlertSound(data.alertSoundUrl || '');
        }
      }
      knownQueueIdsRef.current = currentIds;
    }
  }, []);

  useEffect(() => {
    loadKds();
  }, [loadKds]);

  useEffect(() => {
    if (terminalAuth !== 'authorized') return;
    const id = setInterval(loadKds, 5000);
    return () => clearInterval(id);
  }, [terminalAuth, loadKds]);

  const markReady = async (id) => {
    const res = await fetch(`/api/kds/${id}/ready`, { method: 'POST' });
    if (res.status === 401 || res.status === 403) {
      const errData = await res.json().catch(() => ({}));
      setTerminalAuthError(errData?.error || '');
      setTerminalAuth('unauthorized');
      return;
    }
    loadKds();
  };

  const reopen = async (id) => {
    const res = await fetch(`/api/kds/${id}/reopen`, { method: 'POST' });
    if (res.status === 401 || res.status === 403) {
      const errData = await res.json().catch(() => ({}));
      setTerminalAuthError(errData?.error || '');
      setTerminalAuth('unauthorized');
      return;
    }
    loadKds();
  };

  if (terminalAuth === 'checking') {
    return <div className="auth-page">Verificando autorização da Tela da Cozinha (KDS)...</div>;
  }

  if (terminalAuth === 'unauthorized') {
    return (
      <TerminalActivationView
        scope="kds"
        branding={branding}
        initialError={terminalAuthError}
        onActivated={() => {
          unlockAudio();
          setTerminalAuthError('');
          setTerminalAuth('checking');
          loadKds();
        }}
        onNavigate={onNavigate}
      />
    );
  }

  const getElapsedInfo = (iso) => {
    if (!iso) {
      return { seconds: 0, formatted: '00:00', level: 'normal', label: 'No prazo' };
    }
    const start = new Date(iso).getTime();
    const diffSec = Number.isFinite(start) ? Math.max(0, Math.floor((nowMs - start) / 1000)) : 0;
    const hrs = Math.floor(diffSec / 3600);
    const mins = Math.floor((diffSec % 3600) / 60);
    const secs = diffSec % 60;
    const formatted =
      hrs > 0
        ? `${hrs}:${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`
        : `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;

    if (diffSec >= 600) {
      return { seconds: diffSec, formatted, level: 'urgent', label: 'Atrasado' };
    }
    if (diffSec >= 300) {
      return { seconds: diffSec, formatted, level: 'warn', label: 'Atenção' };
    }
    return { seconds: diffSec, formatted, level: 'normal', label: 'No prazo' };
  };

  return (
    <div className="kds-fullscreen">
      <header className="kds-topbar">
        <div>
          <h1>Cozinha — Fila de Preparo</h1>
          <span>
            Pedidos em preparo por ordem de chegada •{' '}
            <b>{kds.activeQueue.length}</b> na fila
          </span>
        </div>
        <div className="kds-legend" aria-label="Legenda de tempo de espera">
          <span className="kds-legend-pill normal">&lt; 5 min</span>
          <span className="kds-legend-pill warn">5–10 min</span>
          <span className="kds-legend-pill urgent">10+ min</span>
        </div>
      </header>

      <div className="kds-grid">
        {kds.activeQueue.map((order) => {
          const elapsed = getElapsedInfo(order.preparingAt || order.createdAt);
          return (
            <article key={order._id} className={`kds-ticket kds-ticket-${elapsed.level}`}>
              <div className="kds-ticket-head">
                <div className="kds-ticket-id">
                  <strong>SENHA #{String(order.requestNumber).padStart(3, '0')}</strong>
                  <span className="kds-entry-time">Entrada: {formatTime(order.preparingAt || order.createdAt)}</span>
                </div>
                <div className={`kds-elapsed-badge ${elapsed.level}`}>
                  <span className="kds-elapsed-clock">⏱ {elapsed.formatted}</span>
                  <span className="kds-elapsed-status">{elapsed.label}</span>
                </div>
              </div>
              <ul>
                {order.items.map((item, i) => (
                  <li key={i}>
                    <div className="kds-item-title">
                      {item.quantity}x {item.name} {item.size ? `(${item.size})` : ''}
                    </div>
                    {item.flavors?.length > 0 && (
                      <div className="kds-item-sub">Sabores: {item.flavors.map((f) => f.name).join(', ')}</div>
                    )}
                    {item.extras?.length > 0 && (
                      <div className="kds-item-sub">Adicionais: {item.extras.map((e) => e.name).join(', ')}</div>
                    )}
                  </li>
                ))}
              </ul>
              <button className="kds-ready-btn" onClick={() => markReady(order._id)}>
                ✓ MARCAR COMO PRONTO
              </button>
            </article>
          );
        })}
        {kds.activeQueue.length === 0 && <div className="kds-empty">Nenhum pedido aguardando preparo.</div>}
      </div>

      {kds.recentHistory.length > 0 && (
        <section className="kds-history">
          <h3>Histórico Recente (Prontos)</h3>
          <div className="kds-history-chips">
            {kds.recentHistory.map((o) => (
              <div key={o._id} className="kds-hist-chip">
                <span>
                  #{String(o.requestNumber).padStart(3, '0')} ({formatTime(o.readyAt)})
                </span>
                <button onClick={() => reopen(o._id)}>Reverter</button>
              </div>
            ))}
          </div>
        </section>
      )}
    </div>
  );
}

// ==================== PAINEL DE SENHAS — TV SALÃO (RF28, RF29, RF37, RF42, RNF06, RN16) ====================
export function PanelView({ branding, onNavigate }) {
  const [terminalAuth, setTerminalAuth] = useState('checking'); // checking | authorized | unauthorized
  const [terminalAuthError, setTerminalAuthError] = useState('');
  const [panel, setPanel] = useState(null);
  const [isBlinking, setIsBlinking] = useState(false);
  const lastCallSigRef = useRef(null);
  const blinkTokenRef = useRef(0);

  useEffect(() => {
    const handleUnlock = () => {
      unlockAudio();
    };
    window.addEventListener('pointerdown', handleUnlock, { once: true });
    window.addEventListener('keydown', handleUnlock, { once: true });
    return () => {
      window.removeEventListener('pointerdown', handleUnlock);
      window.removeEventListener('keydown', handleUnlock);
    };
  }, []);

  const triggerPanelAlert = useCallback(async (soundUrl) => {
    blinkTokenRef.current += 1;
    const token = blinkTokenRef.current;
    setIsBlinking(true);

    const finishBlink = () => {
      if (blinkTokenRef.current === token) {
        setIsBlinking(false);
      }
    };

    await playAlertSound(soundUrl || '', {
      minDurationMs: 2200,
      onEnd: finishBlink,
    });
  }, []);

  const loadPanel = useCallback(async () => {
    const res = await fetch('/api/panel');
    if (res.status === 401 || res.status === 403) {
      const errData = await res.json().catch(() => ({}));
      setPanel(null);
      lastCallSigRef.current = null;
      setIsBlinking(false);
      setTerminalAuthError(errData?.error || '');
      setTerminalAuth('unauthorized');
      return;
    }
    if (res.ok) {
      const data = await res.json();
      setTerminalAuth('authorized');
      setTerminalAuthError('');
      setPanel(data);

      const lc = data.lastCalled;
      const callSig = lc ? `${lc._id}:${lc.lastCalledAt || lc.readyAt || ''}` : '';
      if (lastCallSigRef.current !== null && callSig !== '' && callSig !== lastCallSigRef.current) {
        triggerPanelAlert(data.alertSoundUrl || '');
      }
      lastCallSigRef.current = callSig;
    }
  }, [triggerPanelAlert]);

  useEffect(() => {
    loadPanel();
  }, [loadPanel]);

  useEffect(() => {
    if (terminalAuth !== 'authorized') return;
    const id = setInterval(loadPanel, 5000);
    return () => clearInterval(id);
  }, [terminalAuth, loadPanel]);

  if (terminalAuth === 'checking') {
    return <div className="auth-page">Verificando autorização do Painel de Senhas...</div>;
  }

  if (terminalAuth === 'unauthorized') {
    return (
      <TerminalActivationView
        scope="painel_senhas"
        branding={branding}
        initialError={terminalAuthError}
        onActivated={() => {
          unlockAudio();
          setTerminalAuthError('');
          setTerminalAuth('checking');
          loadPanel();
        }}
        onNavigate={onNavigate}
      />
    );
  }

  return (
    <div className="panel-fullscreen">
      <header className="panel-topbar">
        <div className="panel-brand">
          <img src={panel?.logoUrl || '/assets/images/logo-mgz.svg'} alt="MGZ" />
          <h1>{panel?.establishmentName || 'MGZ'}</h1>
        </div>
      </header>

      <div className="panel-columns">
        <section className="panel-col ready-col">
          <h2>PRONTOS PARA RETIRADA</h2>
          {panel?.lastCalled && (
            <div className={`panel-highlight ${isBlinking ? 'panel-highlight-blinking' : ''}`}>
              <span>RETIRE AGORA</span>
              <strong>#{String(panel.lastCalled.requestNumber).padStart(3, '0')}</strong>
            </div>
          )}
          <div className="panel-numbers">
            {(panel?.ready || []).map((o) => (
              <span
                key={o._id}
                className={`panel-badge ready ${
                  isBlinking && panel?.lastCalled?._id === o._id ? 'panel-badge-blinking' : ''
                }`}
              >
                #{String(o.requestNumber).padStart(3, '0')}
              </span>
            ))}
          </div>
        </section>

        <section className="panel-col prep-col">
          <h2>EM PREPARO</h2>
          <div className="panel-numbers">
            {(panel?.preparing || []).map((o) => (
              <span key={o._id} className="panel-badge prep">
                #{String(o.requestNumber).padStart(3, '0')}
              </span>
            ))}
          </div>
        </section>
      </div>
    </div>
  );
}
