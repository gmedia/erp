import { Toaster as Sonner, type ToasterProps } from 'sonner';

/**
 * Toaster global (shadcn sonner). Warna memakai token tema (success/destructive)
 * agar toast error jelas di tema terang, gelap, dan ketujuh theme_preset.
 * Di ponsel toast tampil di atas dan memakai safe area, supaya tidak menutupi
 * tombol aksi di bagian bawah layar (mis. "Kirim Pengembalian").
 */
const Toaster = (props: ToasterProps) => {
    return (
        <Sonner
            position="top-center"
            closeButton
            offset={{ top: 'calc(env(safe-area-inset-top, 0px) + 16px)' }}
            mobileOffset={{ top: 'calc(env(safe-area-inset-top, 0px) + 12px)' }}
            toastOptions={{
                classNames: {
                    toast: 'border border-border bg-popover text-popover-foreground shadow-lg',
                    success: '!border-success !bg-success-soft !text-success',
                    error: '!border-destructive !bg-destructive-soft !text-destructive-foreground',
                    warning: '!border-warning !bg-warning-soft !text-warning',
                    info: '!border-info !text-info',
                },
            }}
            {...props}
        />
    );
};

export { Toaster };
