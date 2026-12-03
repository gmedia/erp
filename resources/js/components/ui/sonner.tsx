import { Toaster as Sonner, type ToasterProps } from 'sonner';

const HEADER_HEIGHT = '4rem';

const Toaster = (props: ToasterProps) => {
    return (
        <Sonner
            position="top-center"
            closeButton
            offset={{ top: `calc(${HEADER_HEIGHT} + env(safe-area-inset-top, 0px) + 8px)` }}
            mobileOffset={{ top: `calc(${HEADER_HEIGHT} + env(safe-area-inset-top, 0px) + 8px)` }}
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
