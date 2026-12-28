// Kept out of index.php so that the page can forbid inline scripts.
tailwind.config = {
    theme: {
        extend: {
            colors: {
                bgPrimary: '#0a0812',
                bgSecondary: '#110e22',
                bgGlass: 'rgba(22, 18, 38, 0.7)',
                borderGlass: 'rgba(255, 255, 255, 0.08)',
                accentGlow: 'rgba(168, 85, 247, 0.35)',
                accentPrimary: '#a855f7',
                textPrimary: '#f8fafc',
                textSecondary: '#94a3b8',
                textMuted: '#64748b',
                success: '#10b981',
                successBg: 'rgba(16, 185, 129, 0.15)',
                successBorder: 'rgba(16, 185, 129, 0.3)',
                warning: '#f59e0b',
                warningBg: 'rgba(245, 158, 11, 0.15)',
                warningBorder: 'rgba(245, 158, 11, 0.3)',
                error: '#ef4444',
                errorBg: 'rgba(239, 68, 68, 0.15)',
                errorBorder: 'rgba(239, 68, 68, 0.3)',
                info: '#3b82f6',
                infoBg: 'rgba(59, 130, 246, 0.15)',
                infoBorder: 'rgba(59, 130, 246, 0.3)',
            }
        }
    }
}
