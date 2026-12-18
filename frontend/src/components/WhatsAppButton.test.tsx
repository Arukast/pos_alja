import { MessageCircle } from 'lucide-react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { WhatsAppButton, whatsAppRowAction } from './WhatsAppButton';

describe('WhatsAppButton row-action adaptation', () => {
    it('test_standalone_component_keeps_external_link_semantics', () => {
        const html = renderToStaticMarkup(
            <WhatsAppButton phone="081234567890" message="Halo Budi" label="Pengingat" />
        );

        expect(html).toContain('href="https://wa.me/6281234567890?text=Halo%20Budi"');
        expect(html).toContain('target="_blank"');
        expect(html).toContain('rel="noopener noreferrer"');
        expect(html).toContain('>Pengingat</a>');
    });

    it('test_descriptor_factory_reuses_the_url_builder_with_external_semantics', () => {
        const action = whatsAppRowAction({
            phone: '081234567890',
            message: 'Halo Budi',
            label: 'Pengingat',
            ariaLabel: 'Kirim WhatsApp ke Budi',
        });

        expect(action).not.toBeNull();
        expect(action?.href).toBe('https://wa.me/6281234567890?text=Halo%20Budi');
        expect(action?.external).toBe(true);
        expect(action?.label).toBe('Pengingat');
        expect(action?.ariaLabel).toBe('Kirim WhatsApp ke Budi');
        expect(action?.icon).toBe(MessageCircle);
    });

    it('test_descriptor_factory_returns_null_without_a_valid_phone', () => {
        expect(whatsAppRowAction({ phone: null, message: 'Halo' })).toBeNull();
        expect(whatsAppRowAction({ phone: '123', message: 'Halo' })).toBeNull();
    });

    it('test_descriptor_factory_defaults_label_and_key', () => {
        const action = whatsAppRowAction({ phone: '081234567890', message: 'Halo' });

        expect(action?.label).toBe('WhatsApp');
        expect(action?.key).toBe('whatsapp');
    });
});
