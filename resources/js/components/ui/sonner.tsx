import { Toaster as Sonner, type ToasterProps } from 'sonner';
import { useIsMobile } from '@/hooks/use-mobile';

const HEADER_HEIGHT = '4rem';
const MOBILE_TOP_OFFSET = `calc(${HEADER_HEIGHT} + env(safe-area-inset-top, 0px) + 8px)`;

// Teks selalu memakai foreground popover (kontras tinggi di tema terang & gelap);
// warna status hanya pada bingkai dan ikon, latar tetap soft token.
const Toaster = (props: ToasterProps) => {
    const isMobile = useIsMobile();

    return (
        <Sonner
            position={isMobile ? 'top-center' : 'bottom-right'}
            closeButton
            offset={isMobile ? { top: MOBILE_TOP_OFFSET } : undefined}
            mobileOffset={{ top: MOBILE_TOP_OFFSET }}
            toastOptions={{
                classNames: {
                    toast: 'border border-border bg-popover text-popover-foreground shadow-lg',
                    title: '!text-popover-foreground',
                    description: '!text-popover-foreground',
                    success: '!border-success !bg-success-soft [&_[data-icon]]:text-success',
                    error: '!border-destructive !bg-destructive-soft [&_[data-icon]]:text-destructive',
                    warning: '!border-warning !bg-warning-soft [&_[data-icon]]:text-warning',
                    info: '!border-info [&_[data-icon]]:text-info',
                },
            }}
            {...props}
        />
    );
};

export { Toaster };
