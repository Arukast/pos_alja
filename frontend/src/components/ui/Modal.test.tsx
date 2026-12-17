import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { Modal } from './Modal';

function renderConfirmModal() {
    return renderToStaticMarkup(
        <Modal
            open={false}
            onClose={() => undefined}
            title="Hapus Vinyl?"
            footer={<button type="button">Hapus</button>}
        >
            {null}
        </Modal>
    );
}

describe('Modal confirm layout', () => {
    it('test_footer_only_modal_has_no_empty_body_or_second_divider', () => {
        const html = renderConfirmModal();

        expect(html).not.toContain('flex-1');
        expect(html).not.toContain('border-t border-outline-variant');
    });

    it('test_footer_buttons_have_wider_spacing_on_narrow_screens', () => {
        expect(renderConfirmModal()).toContain('gap-3 sm:gap-2');
    });

    it('test_close_button_has_a_44px_hit_area_on_narrow_screens', () => {
        expect(renderConfirmModal()).toContain('h-11 w-11 sm:h-10 sm:w-10');
    });

    it('test_panel_uses_modal_radius_outline_border_and_overlay_shadow', () => {
        const html = renderConfirmModal();

        expect(html).toContain('rounded-modal');
        expect(html).toContain('border-outline');
        expect(html).toContain('bg-surface');
        expect(html).toContain('shadow-overlay');
        expect(html).toContain('backdrop:bg-scrim');
    });
});
