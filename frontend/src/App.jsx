import React, { useEffect, useState, useCallback } from 'react';
import TotemView from './components/TotemView.jsx';
import {
  LoginView,
  AdminDashboardView,
  AdminProductsView,
  AdminCategoriesView,
  AdminFlavorsExtrasView,
  AdminUsersView,
  CashierView,
  RootView,
  KdsView,
  PanelView,
} from './components/StaffViews.jsx';

export default function App() {
  const [path, setPath] = useState(window.location.pathname || '/');
  const [user, setUser] = useState(null);
  const [authChecked, setAuthChecked] = useState(false);
  const [branding, setBranding] = useState({
    establishmentName: 'MGZ',
    logoUrl: '/assets/images/logo-mgz.svg',
  });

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
    fetch('/api/branding')
      .then((r) => (r.ok ? r.json() : null))
      .then((data) => {
        if (data?.establishmentName || data?.logoUrl) {
          setBranding((prev) => ({
            establishmentName: data.establishmentName || prev.establishmentName,
            logoUrl: data.logoUrl || prev.logoUrl,
          }));
        }
      })
      .catch(() => {});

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
    return <KdsView branding={branding} onNavigate={navigate} />;
  }

  if (path === '/painel') {
    return <PanelView branding={branding} onNavigate={navigate} />;
  }

  if (path === '/login') {
    return <LoginView user={user} branding={branding} onLoginSuccess={setUser} onNavigate={navigate} />;
  }

  const protectedPaths = [
    '/admin',
    '/admin/produtos',
    '/admin/produtos/inativos',
    '/admin/categorias',
    '/admin/categorias/inativas',
    '/admin/sabores',
    '/admin/sabores/inativos',
    '/admin/extras',
    '/admin/extras/inativos',
    '/admin/usuarios',
    '/admin/usuarios/inativos',
    '/caixa',
    '/root',
  ];
  if (protectedPaths.includes(path)) {
    if (!authChecked) {
      return <div className="auth-page">Verificando sessão...</div>;
    }
    if (!user) {
      return <LoginView user={null} branding={branding} onLoginSuccess={setUser} onNavigate={navigate} />;
    }
    if (path === '/admin') {
      return (
        <AdminDashboardView
          user={user}
          branding={branding}
          onUserUpdated={setUser}
          onNavigate={navigate}
          onLogout={handleLogout}
        />
      );
    }
    if (path === '/admin/produtos' || path === '/admin/produtos/inativos') {
      return (
        <AdminProductsView
          user={user}
          branding={branding}
          initialView={path === '/admin/produtos/inativos' ? 'inactive' : 'active'}
          onUserUpdated={setUser}
          onNavigate={navigate}
          onLogout={handleLogout}
        />
      );
    }
    if (path === '/admin/categorias' || path === '/admin/categorias/inativas') {
      return (
        <AdminCategoriesView
          user={user}
          branding={branding}
          initialView={path === '/admin/categorias/inativas' ? 'inactive' : 'active'}
          onUserUpdated={setUser}
          onNavigate={navigate}
          onLogout={handleLogout}
        />
      );
    }
    if (
      path === '/admin/sabores' ||
      path === '/admin/sabores/inativos' ||
      path === '/admin/extras' ||
      path === '/admin/extras/inativos'
    ) {
      const isExtras = path.startsWith('/admin/extras');
      const isInactive = path.endsWith('/inativos');
      return (
        <AdminFlavorsExtrasView
          user={user}
          branding={branding}
          initialSection={isExtras ? 'extras' : 'flavors'}
          initialView={isInactive ? 'inactive' : 'active'}
          onUserUpdated={setUser}
          onNavigate={navigate}
          onLogout={handleLogout}
        />
      );
    }
    if (path === '/admin/usuarios' || path === '/admin/usuarios/inativos') {
      return (
        <AdminUsersView
          user={user}
          branding={branding}
          initialView={path === '/admin/usuarios/inativos' ? 'inactive' : 'active'}
          onUserUpdated={setUser}
          onNavigate={navigate}
          onLogout={handleLogout}
        />
      );
    }
    if (path === '/caixa') {
      return (
        <CashierView
          user={user}
          branding={branding}
          onUserUpdated={setUser}
          onNavigate={navigate}
          onLogout={handleLogout}
        />
      );
    }
    return (
      <RootView
        user={user}
        branding={branding}
        onBrandingUpdated={setBranding}
        onUserUpdated={setUser}
        onNavigate={navigate}
        onLogout={handleLogout}
      />
    );
  }

  return <TotemView branding={branding} onNavigate={navigate} />;
}
