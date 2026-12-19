import { useEffect } from 'react';
import { useLocation, useNavigate } from 'react-router';

import { useAuth } from '../../auth/useAuth';
import { handleGlobalShortcut } from './shortcuts';

export function GlobalShortcuts() {
    const { user } = useAuth();
    const navigate = useNavigate();
    const location = useLocation();
    const role = user?.role;
    const pathname = location.pathname;

    useEffect(() => {
        const handleKeyDown = (event: KeyboardEvent) => {
            handleGlobalShortcut(event, { doc: document, role, pathname, navigate });
        };

        document.addEventListener('keydown', handleKeyDown);

        return () => document.removeEventListener('keydown', handleKeyDown);
    }, [role, pathname, navigate]);

    return null;
}
