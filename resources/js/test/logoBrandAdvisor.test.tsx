import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import LogoBrandAdvisor, { isUploadedLogo, type Advice } from '@/Components/Theme/LogoBrandAdvisor';
import { clearToasts } from '@/Components/ui/toast';
import { json, owner, routeFetch, setPage } from '@/test/inertiaMock';

vi.mock('@inertiajs/react', async () => (await import('@/test/inertiaMock')).inertiaMock);

const LOGO = '/storage/stores/01HZZZZZZZZZZZZZZZZZZZZZZZ/media/01hzzzzzzzzzzzzzzzzzzzzzzz.png';
const tokens = (primary: string) => ({
  primary, primary_foreground: '#FFFFFF', primary_hover: '#1D4ED8', secondary: '#475569', accent: '#1D4ED8',
  background: '#FFFFFF', surface: '#F5F8FF', text: '#0F172A', muted: '#475569', border: '#DCE4F5', success: '#15803D', warning: '#B45309', error: '#B91C1C',
});
const ADVICE: Advice = {
  colours: [{ hex: '#2563EB', share: 0.7, neutral: false, name: 'blue' }, { hex: '#0F172A', share: 0.3, neutral: true, name: 'black' }],
  background: '#FCFCFC',
  brand: '#2563EB',
  monochrome: false,
  palettes: [
    { key: 'clean', name: 'Clean', description: 'White background.', tokens: tokens('#2563EB'), adjusted: false, checks: [{ label: 'Button text on the button', ratio: 5.2, pass: true }] },
    { key: 'soft', name: 'Soft', description: 'A light tint.', tokens: tokens('#2563EB'), adjusted: false, checks: [{ label: 'Button text on the button', ratio: 5.2, pass: true }] },
    { key: 'deep', name: 'Deep', description: 'Strong.', tokens: tokens('#0F172A'), adjusted: true, checks: [{ label: 'Button text on the button', ratio: 17.1, pass: true }] },
  ],
  themes: [
    { key: 'bold', name: 'Bold', tier: 'premium', included: false, score: 80, reason: 'Bright.' },
    { key: 'modern', name: 'Modern', tier: 'business', included: true, score: 75, reason: 'Fresh and confident.' },
    { key: 'default', name: 'Classic', tier: 'basic', included: true, score: 68, reason: 'Calm.' },
  ],
  recommended_theme: 'modern',
};

beforeEach(() => setPage(owner, '/storefront/theme'));
afterEach(() => {
  cleanup();
  clearToasts();
  vi.unstubAllGlobals();
});

describe('colours from the logo (Phase B59)', () => {
  it('knows which logos it can read', () => {
    expect(isUploadedLogo(LOGO)).toBe(true);
    expect(isUploadedLogo(`https://shop.example.com${LOGO}`)).toBe(true);
    expect(isUploadedLogo('https://cdn.example.com/logo.png')).toBe(false);
  });

  it('asks for an uploaded logo instead of an address', () => {
    render(<LogoBrandAdvisor logoUrl="https://cdn.example.com/logo.png" canEdit onApply={vi.fn()} />);
    expect((screen.getByRole('button', { name: /Get theme and brand colours/ }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByText(/Choose the file instead of pasting an address/)).toBeTruthy();
  });

  it('reads the logo, suggests the included theme and applies the chosen colours', async () => {
    let sent: unknown = null;
    vi.stubGlobal('fetch', routeFetch({
      'POST /store/theme/logo-colours': (_url, init) => {
        sent = JSON.parse(String(init.body));

        return json(200, { data: ADVICE });
      },
    }));
    const onApply = vi.fn();
    render(<LogoBrandAdvisor logoUrl={LOGO} canEdit onApply={onApply} />);

    fireEvent.click(screen.getByRole('button', { name: /Get theme and brand colours/ }));
    await screen.findByText('Colours in your logo');
    expect(sent).toEqual({ logo_url: LOGO });

    // The suggestion is the best theme the package has; the better one outside it is shown, not choosable.
    expect((screen.getByRole('radio', { name: /Modern/ }) as HTMLInputElement).checked).toBe(true);
    expect((screen.getByRole('radio', { name: /Bold/ }) as HTMLInputElement).disabled).toBe(true);
    expect(screen.getByText(/would suit your logo best/)).toBeTruthy();
    expect(screen.getByText(/All text is easy to read/)).toBeTruthy();

    fireEvent.click(screen.getByRole('radio', { name: /Deep/ }));
    expect(screen.getByText(/a shade darker than the logo/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: /Use Modern with these colours/ }));
    expect(onApply).toHaveBeenCalledWith('modern', ADVICE.palettes[2].tokens);

    fireEvent.click(screen.getByRole('button', { name: 'Use the colours only' }));
    await waitFor(() => expect(onApply).toHaveBeenLastCalledWith(null, ADVICE.palettes[2].tokens));
  });
});
