import React, { useEffect, useState, useCallback, useRef } from 'react';
import TerminalActivationView from './TerminalActivationView.jsx';

const formatBRL = (v) =>
  new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(v || 0));

const formatCpfMask = (digits) => {
  const d = digits.slice(0, 11);
  if (d.length <= 3) return d;
  if (d.length <= 6) return `${d.slice(0, 3)}.${d.slice(3)}`;
  if (d.length <= 9) return `${d.slice(0, 3)}.${d.slice(3, 6)}.${d.slice(6)}`;
  return `${d.slice(0, 3)}.${d.slice(3, 6)}.${d.slice(6, 9)}-${d.slice(9)}`;
};

const validateCpf = (digits) => {
  if (digits.length !== 11 || /^(\d)\1{10}$/.test(digits)) return false;
  for (let t = 9; t < 11; t++) {
    let sum = 0;
    for (let c = 0; c < t; c++) sum += Number(digits[c]) * (t + 1 - c);
    const d = ((10 * sum) % 11) % 10;
    if (Number(digits[t]) !== d) return false;
  }
  return true;
};

export default function TotemView({ branding, onNavigate }) {
  const [terminalAuth, setTerminalAuth] = useState('checking'); // checking | authorized | unauthorized
  const [terminalAuthError, setTerminalAuthError] = useState('');
  const [screen, setScreen] = useState('welcome'); // welcome | menu | cart | cpf | payment | success
  const [store, setStore] = useState({
    establishmentName: 'MGZ',
    logoUrl: '/assets/images/logo-mgz.svg',
    totemWelcomePhrase: 'Monte seu pedido do seu jeito em poucos toques!',
    totemLogoSizePx: 120,
    cpfEnabled: true,
    inactivityTimeoutSeconds: 60,
    inactivityCountdownSeconds: 15,
    enabledMethods: ['PIX', 'Cartão de Crédito', 'Cartão de Débito', 'Dinheiro'],
  });
  const [categories, setCategories] = useState([]);
  const [products, setProducts] = useState([]);
  const [selectedCategory, setSelectedCategory] = useState('');
  const [searchQuery, setSearchQuery] = useState('');
  const [searchItems, setSearchItems] = useState(null);
  const [loading, setLoading] = useState(true);

  // Customization modal state
  const [customProduct, setCustomProduct] = useState(null);
  const [selSize, setSelSize] = useState('');
  const [selFlavors, setSelFlavors] = useState([]);
  const [selExtras, setSelExtras] = useState([]);
  const [selQty, setSelQty] = useState(1);

  // Cart & Checkout state
  const [cart, setCart] = useState([]);
  const [cpfDigits, setCpfDigits] = useState('');
  const [cpfError, setCpfError] = useState('');
  const [paymentMethod, setPaymentMethod] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [stockAlert, setStockAlert] = useState(null);
  const [confirmedOrder, setConfirmedOrder] = useState(null);

  // RN01 Inactivity Timeout
  const [idleWarning, setIdleWarning] = useState(false);
  const [idleCountdown, setIdleCountdown] = useState(15);
  const lastActivityRef = useRef(Date.now());

  const loadCatalog = useCallback(async (catId = '') => {
    setLoading(true);
    try {
      const url = catId ? `/api/catalog?categoryId=${encodeURIComponent(catId)}` : '/api/catalog';
      const res = await fetch(url);
      if (res.status === 401 || res.status === 403) {
        let errMsg = '';
        try {
          const errData = await res.json();
          errMsg = errData?.error || '';
        } catch {
          errMsg = '';
        }
        setCategories([]);
        setProducts([]);
        setCart([]);
        setCpfDigits('');
        setTerminalAuthError(errMsg);
        setTerminalAuth('unauthorized');
        return;
      }
      const data = await res.json();
      setTerminalAuth('authorized');
      setTerminalAuthError('');
      if (data.store) setStore(data.store);
      if (data.categories) setCategories(data.categories);
      if (data.products) setProducts(data.products);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    loadCatalog('');
  }, [loadCatalog]);

  const resetSession = useCallback(() => {
    setCart([]);
    setCpfDigits('');
    setCpfError('');
    setPaymentMethod('');
    setCustomProduct(null);
    setStockAlert(null);
    setConfirmedOrder(null);
    setSearchQuery('');
    setSearchItems(null);
    setSelectedCategory('');
    setIdleWarning(false);
    setScreen('welcome');
  }, []);

  // RN01: Monitor de inatividade (60s + contagem regressiva 15s)
  useEffect(() => {
    if (screen === 'welcome' || submitting) return;

    const bump = () => {
      lastActivityRef.current = Date.now();
      if (idleWarning) setIdleWarning(false);
    };

    window.addEventListener('pointerdown', bump);
    window.addEventListener('keydown', bump);

    const timer = setInterval(() => {
      const elapsedSec = Math.floor((Date.now() - lastActivityRef.current) / 1000);
      const limit = store.inactivityTimeoutSeconds || 60;
      const countdownMax = store.inactivityCountdownSeconds || 15;

      if (elapsedSec >= limit + countdownMax) {
        resetSession();
      } else if (elapsedSec >= limit) {
        setIdleWarning(true);
        setIdleCountdown(limit + countdownMax - elapsedSec);
      }
    }, 1000);

    return () => {
      window.removeEventListener('pointerdown', bump);
      window.removeEventListener('keydown', bump);
      clearInterval(timer);
    };
  }, [screen, submitting, idleWarning, store.inactivityTimeoutSeconds, store.inactivityCountdownSeconds, resetSession]);

  // Auto-reset na tela de sucesso após 18s (RN06: limpa CPF/carrinho imediatamente)
  useEffect(() => {
    if (screen !== 'success') return;
    const t = setTimeout(() => resetSession(), 18000);
    return () => clearTimeout(t);
  }, [screen, resetSession]);

  // Busca em tempo real (RF40)
  useEffect(() => {
    const trimmed = searchQuery.trim();
    if (!trimmed) {
      setSearchItems(null);
      return;
    }
    const handle = setTimeout(async () => {
      const res = await fetch(`/api/search?q=${encodeURIComponent(trimmed)}`);
      if (res.status === 401 || res.status === 403) {
        const errData = await res.json().catch(() => ({}));
        setTerminalAuthError(errData?.error || '');
        setTerminalAuth('unauthorized');
        return;
      }
      const data = await res.json();
      setSearchItems(data.items || []);
    }, 250);
    return () => clearTimeout(handle);
  }, [searchQuery]);

  const openProductModal = (prod) => {
    if (!prod.available) return;
    setCustomProduct(prod);
    setSelSize(prod.sizes?.[0] || '');
    const firstAvailFlavor = (prod.flavors || []).find((f) => f.available !== false);
    setSelFlavors(firstAvailFlavor ? [firstAvailFlavor.name] : []);
    setSelExtras([]);
    setSelQty(1);
  };

  const toggleFlavor = (name) => {
    setSelFlavors((prev) =>
      prev.includes(name) ? prev.filter((x) => x !== name) : prev.length < 3 ? [...prev, name] : prev
    );
  };

  const toggleExtra = (extra) => {
    setSelExtras((prev) =>
      prev.some((e) => e.name === extra.name) ? prev.filter((e) => e.name !== extra.name) : [...prev, extra]
    );
  };

  const customItemUnitPrice = () => {
    if (!customProduct) return 0;
    const extrasSum = selExtras.reduce((acc, e) => acc + Number(e.additionalPrice || 0), 0);
    return Number(customProduct.price || 0) + extrasSum;
  };

  const addToCart = () => {
    if (!customProduct) return;
    const unit = customItemUnitPrice();
    const entry = {
      uid: `${customProduct._id}-${Date.now()}-${Math.random()}`,
      productId: customProduct._id || customProduct.productId,
      name: customProduct.name,
      image: customProduct.images?.[0] || '/assets/images/logo-mgz.svg',
      size: selSize,
      flavors: [...selFlavors],
      extras: selExtras.map((e) => ({ name: e.name, additionalPrice: Number(e.additionalPrice || 0) })),
      unitPrice: unit,
      quantity: selQty,
    };
    setCart((prev) => [...prev, entry]);
    setCustomProduct(null);
  };

  const updateCartQty = (uid, delta) => {
    setCart((prev) =>
      prev
        .map((item) => (item.uid === uid ? { ...item, quantity: item.quantity + delta } : item))
        .filter((item) => item.quantity > 0)
    );
  };

  const removeCartItem = (uid) => {
    setCart((prev) => prev.filter((item) => item.uid !== uid));
  };

  const cartCount = cart.reduce((acc, i) => acc + i.quantity, 0);
  const cartTotal = cart.reduce((acc, i) => acc + i.unitPrice * i.quantity, 0);

  const proceedFromCart = () => {
    if (cart.length === 0) return;
    setStockAlert(null);
    if (store.cpfEnabled) {
      setScreen('cpf');
    } else {
      setScreen('payment');
    }
  };

  const handleCpfContinue = (skip = false) => {
    if (skip || cpfDigits === '') {
      setCpfDigits('');
      setCpfError('');
      setScreen('payment');
      return;
    }
    if (!validateCpf(cpfDigits)) {
      setCpfError('CPF inválido. Confira os números ou toque em "Prosseguir sem CPF".');
      return;
    }
    setCpfError('');
    setScreen('payment');
  };

  const finalizeOrder = async (method) => {
    setPaymentMethod(method);
    setSubmitting(true);
    setStockAlert(null);
    try {
      const payload = {
        paymentMethod: method,
        customerCpf: cpfDigits || null,
        items: cart.map((i) => ({
          productId: i.productId,
          name: i.name,
          size: i.size,
          quantity: i.quantity,
          flavors: i.flavors,
          extras: i.extras.map((e) => e.name),
        })),
      };

      const res = await fetch('/api/orders', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const data = await res.json();

      if (res.status === 401 || res.status === 403) {
        setCart([]);
        setCpfDigits('');
        setTerminalAuthError(data.error || 'Terminal não autorizado.');
        setTerminalAuth('unauthorized');
        return;
      }

      if (res.status === 409 && data.code === 'STOCK_UNAVAILABLE') {
        const badIndexes = new Set((data.unavailableItems || []).map((u) => u.index));
        setCart((prev) => prev.filter((_, idx) => !badIndexes.has(idx)));
        setStockAlert(data.unavailableItems || []);
        setScreen('cart');
        loadCatalog(selectedCategory);
        return;
      }

      if (!res.ok) {
        alert(data.error || 'Não foi possível concluir o pedido.');
        return;
      }

      // RN06: limpar CPF e carrinho imediatamente após conclusão
      setConfirmedOrder(data);
      setCart([]);
      setCpfDigits('');
      setScreen('success');
    } finally {
      setSubmitting(false);
    }
  };

  if (terminalAuth === 'checking') {
    return <div className="auth-page">Verificando autorização do terminal...</div>;
  }

  if (terminalAuth === 'unauthorized') {
    return (
      <TerminalActivationView
        scope="totem"
        branding={branding}
        initialError={terminalAuthError}
        onActivated={() => {
          setTerminalAuthError('');
          setTerminalAuth('checking');
          setScreen('welcome');
          loadCatalog('');
        }}
        onNavigate={onNavigate}
      />
    );
  }

  // ==================== TELA INICIAL DO TOTEM ====================
  if (screen === 'welcome') {
    const showcaseProducts = products.filter((p) => p.active && p.available && p.images?.[0]).slice(0, 4);
    const logoSizePx = Math.max(64, Math.min(280, Number(store.totemLogoSizePx || 120)));
    return (
      <div className="kiosk-welcome">
        <div className="welcome-content">
          <img
            src={store.logoUrl}
            alt={store.establishmentName}
            className="welcome-logo"
            style={{ height: `${logoSizePx}px`, width: 'auto' }}
          />
          <h1>{store.establishmentName}</h1>
          <p className="welcome-tagline">
            {store.totemWelcomePhrase || 'Monte seu pedido do seu jeito em poucos toques!'}
          </p>

          {showcaseProducts.length > 0 && (
            <div className="welcome-showcase">
              {showcaseProducts.map((p) => (
                <img key={p._id} src={p.images[0]} alt={p.name} />
              ))}
            </div>
          )}

          <button
            className="welcome-cta"
            onClick={() => {
              lastActivityRef.current = Date.now();
              setScreen('menu');
            }}
          >
            TOQUE PARA FAZER SEU PEDIDO
          </button>
          <span className="welcome-hint">Aceitamos PIX, Cartão de Crédito, Débito e Dinheiro no Caixa</span>
        </div>
      </div>
    );
  }

  const displayedProducts = searchItems !== null ? searchItems : products;

  return (
    <div className="kiosk-shell">
      {/* Header limpo do Totem — SEM informações de infraestrutura */}
      <header className="kiosk-header">
        <div className="kiosk-brand" onClick={() => setScreen('menu')}>
          <img src={store.logoUrl} alt={store.establishmentName} />
          <div>
            <strong>{store.establishmentName}</strong>
            <span>Autoatendimento</span>
          </div>
        </div>

        <div className="kiosk-search">
          <span className="search-icon">🔍</span>
          <input
            type="text"
            placeholder="Buscar produto, sabor ou cobertura..."
            value={searchQuery}
            onChange={(e) => {
              setSearchQuery(e.target.value);
              if (screen !== 'menu') setScreen('menu');
            }}
          />
          {searchQuery && (
            <button className="clear-search" onClick={() => setSearchQuery('')}>
              ✕
            </button>
          )}
        </div>

        <div className="kiosk-header-actions">
          {cart.length > 0 && (
            <button className="btn-cancel-order" onClick={resetSession}>
              Cancelar Pedido
            </button>
          )}
        </div>
      </header>

      {/* ==================== TELA DE CARDÁPIO (RF01, RF02, RF40) ==================== */}
      {screen === 'menu' && (
        <div className="kiosk-body">
          {/* Sidebar Lateral de Categorias (RF01) */}
          <aside className="kiosk-sidebar">
            <button
              className={`cat-card ${selectedCategory === '' && !searchQuery ? 'active' : ''}`}
              onClick={() => {
                setSearchQuery('');
                setSelectedCategory('');
                loadCatalog('');
              }}
            >
              <span className="cat-all-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                  <rect x="3" y="3" width="7" height="7" rx="1.5" />
                  <rect x="14" y="3" width="7" height="7" rx="1.5" />
                  <rect x="3" y="14" width="7" height="7" rx="1.5" />
                  <rect x="14" y="14" width="7" height="7" rx="1.5" />
                </svg>
              </span>
              <span>Todos</span>
            </button>

            {categories.map((cat) => (
              <button
                key={cat._id}
                className={`cat-card ${selectedCategory === cat._id && !searchQuery ? 'active' : ''}`}
                onClick={() => {
                  setSearchQuery('');
                  setSelectedCategory(cat._id);
                  loadCatalog(cat._id);
                }}
              >
                {cat.imageUrl ? (
                  <img src={cat.imageUrl} alt={cat.name} className="cat-icon-img" />
                ) : (
                  <span className="cat-icon-fallback" aria-hidden="true">
                    {(cat.name || '?').trim().charAt(0).toUpperCase()}
                  </span>
                )}
                <span>{cat.name}</span>
              </button>
            ))}
          </aside>

          {/* Grid de Produtos com Imagens (RF02) */}
          <section className="kiosk-catalog">
            <div className="catalog-heading">
              <h2>
                {searchQuery
                  ? `Resultados para "${searchQuery}"`
                  : selectedCategory
                  ? categories.find((c) => c._id === selectedCategory)?.name || 'Cardápio'
                  : 'Nosso Cardápio'}
              </h2>
              <span>{displayedProducts.length} opção(ões)</span>
            </div>

            {loading ? (
              <div className="kiosk-empty">Carregando delícias...</div>
            ) : displayedProducts.length === 0 ? (
              <div className="kiosk-empty">
                <p>Nenhum produto encontrado para "{searchQuery}".</p>
                <button className="btn-primary" onClick={() => setSearchQuery('')}>
                  Ver todo o cardápio
                </button>
              </div>
            ) : (
              <div className="product-grid">
                {displayedProducts.map((prod) => (
                  <article
                    key={prod._id || prod.productId}
                    className={`product-card ${!prod.available ? 'sold-out' : ''}`}
                    onClick={() => openProductModal(prod)}
                  >
                    <div className="product-img-wrap">
                      <img
                        src={prod.images?.[0] || '/assets/images/logo-mgz.svg'}
                        alt={prod.name}
                        loading="lazy"
                      />
                      {!prod.available && <div className="sold-out-overlay">ESGOTADO</div>}
                    </div>
                    <div className="product-info">
                      <h3>{prod.name}</h3>
                      <p>{prod.description}</p>
                      <div className="product-footer">
                        <span className="product-price">{formatBRL(prod.price)}</span>
                        <span className="product-cta">
                          {prod.available ? '+ Escolher' : 'Indisponível'}
                        </span>
                      </div>
                    </div>
                  </article>
                ))}
              </div>
            )}
          </section>
        </div>
      )}

      {/* ==================== TELA DE REVISÃO DO CARRINHO (RF04, RF05, RF06) ==================== */}
      {screen === 'cart' && (
        <section className="kiosk-step-page">
          <div className="step-card wide">
            <div className="step-header">
              <h2>Revise seu Pedido</h2>
              <button className="btn-ghost" onClick={() => setScreen('menu')}>
                ← Adicionar mais itens
              </button>
            </div>

            {stockAlert && (
              <div className="stock-alert">
                <strong>Atenção — item(ns) esgotado(s) removido(s) do carrinho:</strong>
                <ul>
                  {stockAlert.map((u, idx) => (
                    <li key={idx}>
                      {u.name} — {u.reason}
                    </li>
                  ))}
                </ul>
              </div>
            )}

            {cart.length === 0 ? (
              <div className="kiosk-empty">
                <p>Seu carrinho está vazio.</p>
                <button className="btn-primary" onClick={() => setScreen('menu')}>
                  Voltar ao Cardápio
                </button>
              </div>
            ) : (
              <>
                <div className="cart-list">
                  {cart.map((item) => (
                    <div key={item.uid} className="cart-row">
                      <img src={item.image} alt={item.name} />
                      <div className="cart-row-details">
                        <h4>
                          {item.name} {item.size && <span className="chip-inline">{item.size}</span>}
                        </h4>
                        {item.flavors.length > 0 && (
                          <p>
                            <strong>Sabores:</strong> {item.flavors.join(', ')}
                          </p>
                        )}
                        {item.extras.length > 0 && (
                          <p>
                            <strong>Adicionais:</strong> {item.extras.map((e) => e.name).join(', ')}
                          </p>
                        )}
                        <span className="cart-item-price">
                          {formatBRL(item.unitPrice * item.quantity)}
                        </span>
                      </div>
                      <div className="qty-stepper">
                        <button onClick={() => updateCartQty(item.uid, -1)}>−</button>
                        <span>{item.quantity}</span>
                        <button onClick={() => updateCartQty(item.uid, 1)}>+</button>
                      </div>
                      <button className="btn-remove" onClick={() => removeCartItem(item.uid)} title="Remover">
                        🗑️
                      </button>
                    </div>
                  ))}
                </div>

                <div className="cart-summary-footer">
                  <button className="btn-danger-outline" onClick={() => setCart([])}>
                    Limpar Carrinho
                  </button>
                  <div className="cart-total-box">
                    <span>Total do Pedido</span>
                    <strong>{formatBRL(cartTotal)}</strong>
                  </div>
                  <button className="btn-primary large" onClick={proceedFromCart}>
                    Continuar →
                  </button>
                </div>
              </>
            )}
          </div>
        </section>
      )}

      {/* ==================== TELA DE CPF OPCIONAL (RF07 / RN06) ==================== */}
      {screen === 'cpf' && (
        <section className="kiosk-step-page">
          <div className="step-card narrow">
            <h2>Deseja CPF na nota?</h2>
            <p className="step-sub">Opcional. Seu CPF será usado apenas no comprovante fiscal.</p>

            <div className="cpf-display">{formatCpfMask(cpfDigits) || '000.000.000-00'}</div>
            {cpfError && <div className="form-error">{cpfError}</div>}

            <div className="keypad">
              {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((d) => (
                <button
                  key={d}
                  onClick={() => {
                    if (cpfDigits.length < 11) setCpfDigits((p) => p + d);
                    setCpfError('');
                  }}
                >
                  {d}
                </button>
              ))}
              <button className="key-alt" onClick={() => setCpfDigits('')}>
                Limpar
              </button>
              <button
                onClick={() => {
                  if (cpfDigits.length < 11) setCpfDigits((p) => p + '0');
                  setCpfError('');
                }}
              >
                0
              </button>
              <button className="key-alt" onClick={() => setCpfDigits((p) => p.slice(0, -1))}>
                ⌫
              </button>
            </div>

            <div className="step-actions">
              <button className="btn-ghost" onClick={() => setScreen('cart')}>
                ← Voltar
              </button>
              <button className="btn-secondary" onClick={() => handleCpfContinue(true)}>
                Prosseguir sem CPF
              </button>
              <button
                className="btn-primary"
                disabled={cpfDigits.length === 0}
                onClick={() => handleCpfContinue(false)}
              >
                Confirmar CPF →
              </button>
            </div>
          </div>
        </section>
      )}

      {/* ==================== TELA DE PAGAMENTO (RF08) ==================== */}
      {screen === 'payment' && (
        <section className="kiosk-step-page">
          <div className="step-card wide">
            <div className="step-header">
              <h2>Escolha a Forma de Pagamento</h2>
              <div className="pay-total-pill">Total: {formatBRL(cartTotal)}</div>
            </div>

            {submitting ? (
              <div className="processing-box">
                <div className="spinner" />
                <h3>
                  {paymentMethod === 'Dinheiro'
                    ? 'Registrando pedido com pagamento pendente...'
                    : `Processando ${paymentMethod}...`}
                </h3>
                <p>
                  {paymentMethod === 'Dinheiro'
                    ? 'Gerando sua senha para apresentação no balcão.'
                    : 'Aguarde a confirmação do seu pedido.'}
                </p>
              </div>
            ) : (
              <div className="payment-grid">
                {[
                  { id: 'PIX', icon: '📱', title: 'PIX', desc: 'QR Code instantâneo no totem' },
                  { id: 'Cartão de Crédito', icon: '💳', title: 'Cartão de Crédito', desc: 'Aproxime ou insira na maquininha' },
                  { id: 'Cartão de Débito', icon: '💳', title: 'Cartão de Débito', desc: 'Aproxime ou insira na maquininha' },
                  {
                    id: 'Dinheiro',
                    icon: '💵',
                    title: 'Dinheiro (Pagar no Balcão)',
                    desc: 'Registra pagamento pendente e gera senha para confirmar no caixa',
                  },
                ]
                  .filter((m) => store.enabledMethods?.includes(m.id))
                  .map((m) => (
                    <button key={m.id} className="payment-card" onClick={() => finalizeOrder(m.id)}>
                      <span className="pay-icon">{m.icon}</span>
                      <strong>{m.title}</strong>
                      <span>{m.desc}</span>
                    </button>
                  ))}
              </div>
            )}

            {!submitting && (
              <div className="step-actions">
                <button className="btn-ghost" onClick={() => setScreen(store.cpfEnabled ? 'cpf' : 'cart')}>
                  ← Voltar
                </button>
              </div>
            )}
          </div>
        </section>
      )}

      {/* ==================== TELA DE CONFIRMAÇÃO / SENHA (RF08 / RF09 / RF10) ==================== */}
      {screen === 'success' && confirmedOrder && (() => {
        const isCashPending =
          confirmedOrder.paymentMethod === 'Dinheiro' || confirmedOrder.status === 'Pendente';
        const formattedTicket = `#${String(confirmedOrder.requestNumber).padStart(3, '0')}`;

        return (
          <section className="kiosk-step-page">
            <div className={`step-card narrow success-card ${isCashPending ? 'cash-pending-card' : ''}`}>
              <div className={isCashPending ? 'pending-badge-icon' : 'success-check'}>
                {isCashPending ? '💵' : '✓'}
              </div>

              <h2>{isCashPending ? 'Pagamento Pendente no Balcão' : 'Pedido Confirmado!'}</h2>

              {isCashPending && (
                <div className="pending-status-pill">AGUARDANDO CONFIRMAÇÃO NO CAIXA</div>
              )}

              <p className="ticket-label">
                {isCashPending ? 'APRESENTE ESTA SENHA NO BALCÃO' : 'SUA SENHA DE ATENDIMENTO'}
              </p>
              <div className={`ticket-number ${isCashPending ? 'pending' : ''}`}>{formattedTicket}</div>

              <div className={isCashPending ? 'cash-instruction-box' : 'success-instruction'}>
                {isCashPending ? (
                  <>
                    <strong>Dirija-se ao balcão/caixa com a senha {formattedTicket}</strong>
                    <p>
                      Informe esta senha ao operador de caixa para efetuar o pagamento em dinheiro.
                      O seu pedido só será liberado para preparo na cozinha e exibido no painel de
                      retirada após a confirmação do pagamento.
                    </p>
                  </>
                ) : (
                  confirmedOrder.instructions
                )}
              </div>

              <div className="receipt-meta">
                <div>
                  <span>Status do Pagamento:</span>{' '}
                  <strong>{isCashPending ? 'Pendente (Dinheiro no Balcão)' : 'Efetuado'}</strong>
                </div>
                <div>
                  <span>{isCashPending ? 'Valor a Pagar no Caixa:' : 'Total Pago:'}</span>{' '}
                  <strong>{formatBRL(confirmedOrder.total)}</strong>
                </div>
                {confirmedOrder.maskedCpf && (
                  <div>
                    <span>CPF na Nota:</span> <strong>{confirmedOrder.maskedCpf}</strong>
                  </div>
                )}
                {confirmedOrder.items?.length > 0 && (
                  <div className="receipt-items-summary">
                    <span>Itens do Pedido:</span>
                    <ul>
                      {confirmedOrder.items.map((it, idx) => (
                        <li key={idx}>
                          {it.quantity}x {it.name} {it.size ? `(${it.size})` : ''} — {formatBRL(it.subtotal)}
                        </li>
                      ))}
                    </ul>
                  </div>
                )}
              </div>

              <button className="btn-primary large" onClick={resetSession}>
                {isCashPending ? 'Entendi — Novo Atendimento' : 'Fazer Novo Pedido'}
              </button>
            </div>
          </section>
        );
      })()}

      {/* ==================== BARRA FLUTUANTE DO CARRINHO (RF04) ==================== */}
      {screen === 'menu' && cartCount > 0 && (
        <div className="floating-cart-bar" onClick={() => setScreen('cart')}>
          <div className="floating-cart-left">
            <span className="cart-bubble">{cartCount}</span>
            <div>
              <strong>{cartCount === 1 ? '1 item no carrinho' : `${cartCount} itens no carrinho`}</strong>
              <span>Toque para revisar ou finalizar</span>
            </div>
          </div>
          <div className="floating-cart-right">
            <strong>{formatBRL(cartTotal)}</strong>
            <span className="btn-checkout-pill">Ver Carrinho →</span>
          </div>
        </div>
      )}

      {/* ==================== MODAL DE PERSONALIZAÇÃO (RF03) ==================== */}
      {customProduct && (
        <div className="modal-backdrop" onClick={() => setCustomProduct(null)}>
          <div className="modal-box" onClick={(e) => e.stopPropagation()}>
            <button className="modal-close" onClick={() => setCustomProduct(null)}>
              ✕
            </button>

            <div className="modal-hero">
              <img src={customProduct.images?.[0] || '/assets/images/logo-mgz.svg'} alt={customProduct.name} />
              <div>
                <h3>{customProduct.name}</h3>
                <p>{customProduct.description}</p>
                <span className="modal-base-price">A partir de {formatBRL(customProduct.price)}</span>
              </div>
            </div>

            {customProduct.sizes?.length > 0 && (
              <div className="custom-group">
                <h4>Escolha o Tamanho</h4>
                <div className="option-pills">
                  {customProduct.sizes.map((sz) => (
                    <button
                      key={sz}
                      className={`opt-pill ${selSize === sz ? 'selected' : ''}`}
                      onClick={() => setSelSize(sz)}
                    >
                      {sz}
                    </button>
                  ))}
                </div>
              </div>
            )}

            {customProduct.flavors?.length > 0 && (
              <div className="custom-group">
                <h4>Sabores (selecione até 3)</h4>
                <div className="option-pills">
                  {customProduct.flavors.map((fl) => {
                    const disabled = fl.available === false;
                    return (
                      <button
                        key={fl.name}
                        disabled={disabled}
                        className={`opt-pill ${selFlavors.includes(fl.name) ? 'selected' : ''} ${
                          disabled ? 'disabled' : ''
                        }`}
                        onClick={() => !disabled && toggleFlavor(fl.name)}
                      >
                        {fl.name} {disabled && '(Esgotado)'}
                      </button>
                    );
                  })}
                </div>
              </div>
            )}

            {customProduct.extras?.length > 0 && (
              <div className="custom-group">
                <h4>Coberturas e Adicionais</h4>
                <div className="option-pills">
                  {customProduct.extras.map((ex) => {
                    const active = selExtras.some((e) => e.name === ex.name);
                    const disabled = ex.available === false;
                    return (
                      <button
                        key={ex.name}
                        disabled={disabled}
                        className={`opt-pill ${active ? 'selected' : ''} ${
                          disabled ? 'disabled' : ''
                        }`}
                        onClick={() => !disabled && toggleExtra(ex)}
                      >
                        {ex.name} ({Number(ex.additionalPrice || 0) > 0 ? `+${formatBRL(ex.additionalPrice)}` : 'Gratuito'})
                        {disabled ? ' (Esgotado)' : ''}
                      </button>
                    );
                  })}
                </div>
              </div>
            )}

            <div className="modal-footer">
              <div className="qty-stepper large">
                <button onClick={() => setSelQty((q) => Math.max(1, q - 1))}>−</button>
                <span>{selQty}</span>
                <button onClick={() => setSelQty((q) => q + 1)}>+</button>
              </div>
              <button className="btn-primary large" onClick={addToCart}>
                Adicionar ao Carrinho • {formatBRL(customItemUnitPrice() * selQty)}
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ==================== MODAL DE INATIVIDADE (RN01) ==================== */}
      {idleWarning && (
        <div className="modal-backdrop">
          <div className="modal-box idle-modal">
            <h3>Ainda está aí?</h3>
            <p>
              Por segurança, seu pedido será reiniciado em <strong>{idleCountdown} segundos</strong>.
            </p>
            <div className="step-actions">
              <button className="btn-ghost" onClick={resetSession}>
                Cancelar Pedido
              </button>
              <button
                className="btn-primary large"
                onClick={() => {
                  lastActivityRef.current = Date.now();
                  setIdleWarning(false);
                }}
              >
                Sim, continuar pedido!
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
