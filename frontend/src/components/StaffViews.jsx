import React, { useEffect, useState, useCallback } from 'react';

const formatBRL = (v) =>
  new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(v || 0));

const formatTime = (iso) => {
  if (!iso) return '—';
  return new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
};

// ==================== LOGIN (RF12) ====================
export function LoginView({ user, onLoginSuccess, onNavigate }) {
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
        <img src="/assets/images/logo-mgz.svg" alt="MGZ" className="auth-logo" />
        <h1>Área Restrita — MGZ</h1>
        <p className="auth-sub">Acesso autenticado por perfil (Caixa, Administrador ou Root)</p>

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
                <button className="btn-primary" onClick={() => onNavigate('/admin')}>
                  Ir para Dashboard Admin
                </button>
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
          <button className="btn-ghost" onClick={() => onNavigate('/kds')}>
            Tela Cozinha (KDS)
          </button>
          <button className="btn-ghost" onClick={() => onNavigate('/painel')}>
            Painel de Senhas
          </button>
        </div>
      </div>
    </div>
  );
}

// ==================== BARRA SUPERIOR DA ÁREA INTERNA ====================
function StaffNav({ user, currentPath, onNavigate, onLogout }) {
  return (
    <header className="staff-header">
      <div className="staff-brand">
        <img src="/assets/images/logo-mgz.svg" alt="MGZ" />
        <div>
          <strong>MGZ Gestão</strong>
          <span>
            {user?.name} • Perfil: <b>{user?.role}</b>
          </span>
        </div>
      </div>

      <nav className="staff-nav">
        <button className={currentPath === '/caixa' ? 'active' : ''} onClick={() => onNavigate('/caixa')}>
          Caixa
        </button>
        {(user?.role === 'admin' || user?.role === 'root') && (
          <button className={currentPath === '/admin' ? 'active' : ''} onClick={() => onNavigate('/admin')}>
            Admin & Dashboards
          </button>
        )}
        {user?.role === 'root' && (
          <button className={currentPath === '/root' ? 'active' : ''} onClick={() => onNavigate('/root')}>
            Módulo Root
          </button>
        )}
        <button onClick={() => onNavigate('/kds')}>Tela KDS</button>
        <button onClick={() => onNavigate('/painel')}>Painel Senhas</button>
        <button onClick={() => onNavigate('/')}>Totem</button>
        <button className="btn-logout" onClick={onLogout}>
          Sair
        </button>
      </nav>
    </header>
  );
}

// ==================== ADMIN & DASHBOARDS (RF15, RF20 — PROTEGIDO) ====================
export function AdminView({ user, onNavigate, onLogout }) {
  const [dashboard, setDashboard] = useState(null);
  const [products, setProducts] = useState([]);
  const [error, setError] = useState('');

  const loadData = useCallback(async () => {
    const [dRes, pRes] = await Promise.all([fetch('/api/dashboard'), fetch('/api/admin/products')]);
    if (dRes.status === 401) {
      onNavigate('/login');
      return;
    }
    if (dRes.status === 403) {
      setError('Acesso restrito aos perfis Administrador ou Root.');
      return;
    }
    setDashboard(await dRes.json());
    const pData = await pRes.json();
    setProducts(pData.products || []);
  }, [onNavigate]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const toggleAvailability = async (prod) => {
    await fetch(`/api/admin/products/${prod._id}/availability`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ available: !prod.available }),
    });
    loadData();
  };

  if (error) {
    return (
      <div className="staff-shell">
        <StaffNav user={user} currentPath="/admin" onNavigate={onNavigate} onLogout={onLogout} />
        <div className="staff-main">
          <div className="form-error">{error}</div>
        </div>
      </div>
    );
  }

  const maxRev = Math.max(...(dashboard?.monthlyRevenue || []).map((m) => Number(m.revenue || 0)), 1);

  return (
    <div className="staff-shell">
      <StaffNav user={user} currentPath="/admin" onNavigate={onNavigate} onLogout={onLogout} />
      <main className="staff-main">
        <h2>Dashboards Comerciais (Histórico 2+ Meses)</h2>

        <div className="kpi-grid">
          <div className="kpi-card">
            <span>Total de Pedidos</span>
            <strong>{dashboard?.summary?.totalOrders ?? '—'}</strong>
          </div>
          <div className="kpi-card">
            <span>Faturamento (Pedidos Pagos)</span>
            <strong>{formatBRL(dashboard?.summary?.grossRevenue)}</strong>
          </div>
          <div className="kpi-card">
            <span>Período Analisado</span>
            <strong>
              {dashboard?.summary?.firstOrderAt
                ? `${new Date(dashboard.summary.firstOrderAt).toLocaleDateString('pt-BR')} — ${new Date(
                    dashboard.summary.lastOrderAt
                  ).toLocaleDateString('pt-BR')}`
                : '—'}
            </strong>
          </div>
        </div>

        <div className="staff-two-col">
          <div className="staff-card">
            <h3>Faturamento Mensal</h3>
            <div className="bar-chart">
              {(dashboard?.monthlyRevenue || []).map((m) => (
                <div key={m._id} className="bar-row">
                  <span className="bar-label">{m._id}</span>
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
          </div>

          <div className="staff-card">
            <h3>Pagamentos por Método</h3>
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
          </div>
        </div>

        <div className="staff-two-col">
          <div className="staff-card">
            <h3>Produtos Mais Vendidos</h3>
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
          </div>

          <div className="staff-card">
            <h3>Controle de Estoque / Disponibilidade (RF15)</h3>
            <p className="hint-text">
              Alterações atualizam imediatamente o Totem e a Busca (invalidação Redis + sync Elasticsearch).
            </p>
            <div className="stock-list">
              {products
                .filter((p) => p.active)
                .map((prod) => (
                  <div key={prod._id} className="stock-row">
                    <div className="stock-item-info">
                      <img src={prod.images?.[0]} alt={prod.name} />
                      <div>
                        <strong>{prod.name}</strong>
                        <span>{formatBRL(prod.price)}</span>
                      </div>
                    </div>
                    <button
                      className={prod.available ? 'btn-avail-on' : 'btn-avail-off'}
                      onClick={() => toggleAvailability(prod)}
                    >
                      {prod.available ? 'Disponível' : 'Esgotado'}
                    </button>
                  </div>
                ))}
            </div>
          </div>
        </div>
      </main>
    </div>
  );
}

// ==================== CAIXA (RF23-RF27 — PROTEGIDO) ====================
export function CashierView({ user, onNavigate, onLogout }) {
  const [data, setData] = useState({ pendingCash: [], activePaid: [] });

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
    await fetch(url, { method: 'POST' });
    loadOrders();
  };

  return (
    <div className="staff-shell">
      <StaffNav user={user} currentPath="/caixa" onNavigate={onNavigate} onLogout={onLogout} />
      <main className="staff-main">
        <div className="staff-two-col">
          <div className="staff-card">
            <h2>Aguardando Pagamento em Dinheiro (RF23–RF25)</h2>
            {data.pendingCash.length === 0 ? (
              <p className="hint-text">Nenhum pedido pendente em dinheiro no momento.</p>
            ) : (
              data.pendingCash.map((o) => (
                <div key={o._id} className="cashier-order-card pending">
                  <div className="co-head">
                    <strong>Senha #{o.requestNumber}</strong>
                    <span className="co-price">{formatBRL(o.total)}</span>
                  </div>
                  <p className="co-items">
                    {o.items.map((i) => `${i.quantity}x ${i.name}`).join(' • ')}
                  </p>
                  {o.customerCpf && <p className="co-cpf">CPF para NF: {o.customerCpf}</p>}
                  <div className="co-actions">
                    <button className="btn-avail-on" onClick={() => postAction(`/api/cashier/orders/${o._id}/confirm`)}>
                      Confirmar Recebimento
                    </button>
                    <button className="btn-danger-outline" onClick={() => postAction(`/api/cashier/orders/${o._id}/cancel`)}>
                      Cancelar
                    </button>
                  </div>
                </div>
              ))
            )}
          </div>

          <div className="staff-card">
            <h2>Pedidos Pagos — Preparo e Entrega (RF26)</h2>
            {data.activePaid.map((o) => (
              <div key={o._id} className="cashier-order-card">
                <div className="co-head">
                  <strong>
                    Senha #{o.requestNumber} <span className={`status-tag ${o.status === 'Pronto' ? 'ready' : 'prep'}`}>{o.status}</span>
                  </strong>
                  <span>{formatTime(o.createdAt)}</span>
                </div>
                <p className="co-items">{o.items.map((i) => `${i.quantity}x ${i.name}`).join(' • ')}</p>
                {o.customerCpf && <p className="co-cpf">CPF para NF: {o.customerCpf}</p>}
                <div className="co-actions">
                  <button className="btn-primary" onClick={() => postAction(`/api/cashier/orders/${o._id}/advance`)}>
                    {o.status === 'Em Preparo' ? 'Marcar Pronto e Chamar' : 'Confirmar Entrega (Baixa)'}
                  </button>
                </div>
              </div>
            ))}
          </div>
        </div>
      </main>
    </div>
  );
}

// ==================== MÓDULO ROOT (RF30-RF35 — SOMENTE ROOT) ====================
export function RootView({ user, onNavigate, onLogout }) {
  const [diag, setDiag] = useState(null);
  const [form, setForm] = useState(null);
  const [savedMsg, setSavedMsg] = useState('');
  const [error, setError] = useState('');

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
      setForm({
        establishmentName: d.settings.establishmentName,
        kitchenOutputMode: d.settings.kitchenOutputMode,
        cpfEnabled: Boolean(d.settings.cpfEnabled),
        inactivityTimeoutSeconds: d.settings.inactivityTimeoutSeconds,
        panelReadyDisplayMinutes: d.settings.panelReadyDisplayMinutes,
      });
    }
  }, [onNavigate]);

  useEffect(() => {
    loadRoot();
  }, [loadRoot]);

  const saveSettings = async (e) => {
    e.preventDefault();
    setSavedMsg('');
    const res = await fetch('/api/root/settings', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(form),
    });
    if (res.ok) {
      setSavedMsg('Configurações salvas com sucesso!');
      loadRoot();
    }
  };

  if (error) {
    return (
      <div className="staff-shell">
        <StaffNav user={user} currentPath="/root" onNavigate={onNavigate} onLogout={onLogout} />
        <div className="staff-main">
          <div className="form-error">{error}</div>
        </div>
      </div>
    );
  }

  return (
    <div className="staff-shell">
      <StaffNav user={user} currentPath="/root" onNavigate={onNavigate} onLogout={onLogout} />
      <main className="staff-main">
        <h2>Módulo Root — Configuração Técnica e Diagnóstico</h2>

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
              <h3>Parâmetros Operacionais e Cozinha (RF30 / RF33 / RN11)</h3>
              <label>
                Nome do Estabelecimento
                <input
                  type="text"
                  value={form.establishmentName}
                  onChange={(e) => setForm({ ...form, establishmentName: e.target.value })}
                />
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
      </main>
    </div>
  );
}

// ==================== TELA DA COZINHA — KDS (RF37-RF39, RNF09) ====================
export function KdsView({ onNavigate }) {
  const [kds, setKds] = useState({ kitchenOutputMode: 'Híbrido', activeQueue: [], recentHistory: [] });

  const loadKds = useCallback(async () => {
    const res = await fetch('/api/kds');
    if (res.ok) setKds(await res.json());
  }, []);

  useEffect(() => {
    loadKds();
    const id = setInterval(loadKds, 5000);
    return () => clearInterval(id);
  }, [loadKds]);

  const markReady = async (id) => {
    await fetch(`/api/kds/${id}/ready`, { method: 'POST' });
    loadKds();
  };

  const reopen = async (id) => {
    await fetch(`/api/kds/${id}/reopen`, { method: 'POST' });
    loadKds();
  };

  return (
    <div className="kds-fullscreen">
      <header className="kds-topbar">
        <div>
          <h1>Cozinha — Fila de Preparo (KDS)</h1>
          <span>Modo ativo: {kds.kitchenOutputMode} • Ordem FIFO</span>
        </div>
        <button className="btn-ghost-dark" onClick={() => onNavigate('/')}>
          ← Totem
        </button>
      </header>

      <div className="kds-grid">
        {kds.activeQueue.map((order) => (
          <article key={order._id} className="kds-ticket">
            <div className="kds-ticket-head">
              <strong>SENHA #{String(order.requestNumber).padStart(3, '0')}</strong>
              <span>{formatTime(order.preparingAt)}</span>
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
        ))}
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

// ==================== PAINEL DE SENHAS — TV SALÃO (RF28, RF29, RNF06) ====================
export function PanelView({ onNavigate }) {
  const [panel, setPanel] = useState(null);

  const loadPanel = useCallback(async () => {
    const res = await fetch('/api/panel');
    if (res.ok) setPanel(await res.json());
  }, []);

  useEffect(() => {
    loadPanel();
    const id = setInterval(loadPanel, 5000);
    return () => clearInterval(id);
  }, [loadPanel]);

  return (
    <div className="panel-fullscreen">
      <header className="panel-topbar">
        <div className="panel-brand">
          <img src={panel?.logoUrl || '/assets/images/logo-mgz.svg'} alt="MGZ" />
          <h1>{panel?.establishmentName || 'MGZ Sorveteria & Açaí'}</h1>
        </div>
        <button className="btn-ghost-dark" onClick={() => onNavigate('/')}>
          ← Totem
        </button>
      </header>

      <div className="panel-columns">
        <section className="panel-col ready-col">
          <h2>PRONTOS PARA RETIRADA</h2>
          {panel?.lastCalled && (
            <div className="panel-highlight">
              <span>RETIRE AGORA</span>
              <strong>#{String(panel.lastCalled.requestNumber).padStart(3, '0')}</strong>
            </div>
          )}
          <div className="panel-numbers">
            {(panel?.ready || []).map((o) => (
              <span key={o._id} className="panel-badge ready">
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
