import React, { useState } from 'react';

const SCOPE_META = {
  totem: {
    title: 'Ativação do Totem de Autoatendimento',
    subtitle: 'Este dispositivo ainda não está autorizado a exibir o cardápio ou registrar pedidos.',
    placeholder: 'Ex.: mgz_totem_...',
    devicePlaceholder: 'Ex.: Totem Entrada 01',
  },
  painel_senhas: {
    title: 'Ativação do Painel de Senhas',
    subtitle: 'Este dispositivo ainda não está autorizado a exibir o painel de retirada de senhas.',
    placeholder: 'Ex.: mgz_painel_...',
    devicePlaceholder: 'Ex.: TV Salão Principal',
  },
  kds: {
    title: 'Ativação da Tela da Cozinha (KDS)',
    subtitle: 'Este dispositivo ainda não está autorizado a visualizar ou concluir pedidos da cozinha.',
    placeholder: 'Ex.: mgz_kds_...',
    devicePlaceholder: 'Ex.: Tablet Cozinha 01',
  },
};

export default function TerminalActivationView({ scope, branding, initialError = '', onActivated, onNavigate }) {
  const meta = SCOPE_META[scope] || SCOPE_META.totem;
  const [mode, setMode] = useState('key'); // 'key' | 'root'
  const [apiKey, setApiKey] = useState('');
  const [rootUser, setRootUser] = useState('');
  const [rootPassword, setRootPassword] = useState('');
  const [terminalName, setTerminalName] = useState('');
  const [error, setError] = useState(initialError);
  const [loading, setLoading] = useState(false);

  const handleSubmit = async (e) => {
    e.preventDefault();
    setError('');
    setLoading(true);
    try {
      const payload =
        mode === 'key'
          ? { scope, apiKey: apiKey.trim() }
          : {
              scope,
              rootUser: rootUser.trim(),
              rootPassword,
              terminalName: terminalName.trim(),
            };

      const res = await fetch('/api/terminals/activate', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      if (!res.ok) {
        setError(data.error || 'Não foi possível autorizar este terminal.');
        return;
      }
      setApiKey('');
      setRootPassword('');
      if (onActivated) onActivated(data.terminal || null);
    } catch {
      setError('Erro de conexão com o servidor ao ativar o terminal.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="auth-page">
      <div className="auth-card terminal-activation-card">
        <img
          src={branding?.logoUrl || '/assets/images/logo-mgz.svg'}
          alt={branding?.establishmentName || 'MGZ'}
          className="auth-logo"
        />
        <span className="terminal-lock-badge">Terminal Não Autorizado</span>
        <h1>{meta.title}</h1>
        <p className="auth-sub">{meta.subtitle}</p>

        <div className="subview-switcher terminal-mode-tabs">
          <button
            type="button"
            className={`subview-tab ${mode === 'key' ? 'active' : ''}`}
            onClick={() => {
              setMode('key');
              setError('');
            }}
          >
            Chave de Terminal
          </button>
          <button
            type="button"
            className={`subview-tab ${mode === 'root' ? 'active' : ''}`}
            onClick={() => {
              setMode('root');
              setError('');
            }}
          >
            Parear com Root
          </button>
        </div>

        <form onSubmit={handleSubmit} className="auth-form">
          {mode === 'key' ? (
            <label>
              Chave de Acesso do Terminal ({scope}) *
              <input
                type="password"
                value={apiKey}
                onChange={(e) => setApiKey(e.target.value)}
                placeholder={meta.placeholder}
                autoComplete="off"
                required
              />
            </label>
          ) : (
            <>
              <label>
                Nome deste Dispositivo (opcional)
                <input
                  type="text"
                  value={terminalName}
                  onChange={(e) => setTerminalName(e.target.value)}
                  placeholder={meta.devicePlaceholder}
                />
              </label>
              <label>
                Usuário Root *
                <input
                  type="text"
                  value={rootUser}
                  onChange={(e) => setRootUser(e.target.value)}
                  placeholder="root"
                  autoComplete="username"
                  required
                />
              </label>
              <label>
                Senha Root *
                <input
                  type="password"
                  value={rootPassword}
                  onChange={(e) => setRootPassword(e.target.value)}
                  placeholder="Digite a senha do usuário root"
                  autoComplete="current-password"
                  required
                />
              </label>
            </>
          )}

          {error && <div className="form-error">{error}</div>}

          <button type="submit" className="btn-primary large" disabled={loading}>
            {loading ? 'Validando terminal...' : 'Ativar este Dispositivo'}
          </button>
        </form>

        <div className="auth-footer-links">
          <button type="button" className="btn-ghost" onClick={() => onNavigate('/login')}>
            Acesso Administrativo / Root →
          </button>
        </div>
      </div>
    </div>
  );
}
