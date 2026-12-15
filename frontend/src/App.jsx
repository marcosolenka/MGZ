import React, { useEffect, useState, useCallback } from 'react';
import TotemView from './components/TotemView.jsx';
import { LoginView, AdminView, CashierView, RootView, KdsView, PanelView } from './components/StaffViews.jsx';

export default function App() {
  const [path, setPath] = useState(window.location.pathname || '/');
  const [user, setUser] = useState(null);
  const [authChecked, setAuthChecked] = useState(false);

  const navigate = useCallback((to) => {
    window.history.pushState({}, '', to);
    setPath(to);
  }, []);

  useEffect(() => {
    const onPop = () => setPath(window.location.pathname || '/');
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);

  useEffect(() => {
    fetch('/api/auth/me')
      .then((r) => (r.ok ? r.json() : null))
      .then((data) => {
        if (data?.authenticated && data.user) setUser(data.user);
      })
      .finally(() => setAuthChecked(true));
  }, []);

  const handleLogout = async () => {
    await fetch('/api/auth/logout', { method: 'POST' });
    setUser(null);
    navigate('/login');
  };

  if (path === '/kds') {
    return <KdsView onNavigate={navigate} />;
  }

  if (path === '/painel') {
    return <PanelView onNavigate={navigate} />;
  }

  if (path === '/login') {
    return <LoginView user={user} onLoginSuccess={setUser} onNavigate={navigate} />;
  }

  if (path === '/admin' || path === '/caixa' || path === '/root') {
    if (!authChecked) {
      return <div className="auth-page">Verificando sessão...</div>;
    }
    if (!user) {
      return <LoginView user={null} onLoginSuccess={setUser} onNavigate={navigate} />;
    }
    if (path === '/admin') {
      return <AdminView user={user} onNavigate={navigate} onLogout={handleLogout} />;
    }
    if (path === '/caixa') {
      return <CashierView user={user} onNavigate={navigate} onLogout={handleLogout} />;
    }
    return <RootView user={user} onNavigate={navigate} onLogout={handleLogout} />;
  }

  return <TotemView onNavigate={navigate} />;
}
