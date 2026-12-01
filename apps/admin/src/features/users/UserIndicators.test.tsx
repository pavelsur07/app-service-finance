// @vitest-environment jsdom
import { afterEach, expect, test } from 'vitest';
import { cleanup, render } from '../../../tests/dom';
import { TariffStatus } from './UserIndicators';

afterEach(cleanup);

const grace = 'Льготный период · до 02.12.2026';

test('compact grace pill uses the short label and keeps the full one in title', async () => {
  await render(<TariffStatus status="grace" label={grace} compact />);
  const label = document.querySelector('bdi');
  expect(label?.textContent).toBe('Льготный до 02.12.2026');
  expect(label?.getAttribute('title')).toBe(grace);
});

test('full grace pill and other compact statuses keep the label as is', async () => {
  await render(<TariffStatus status="grace" label={grace} />);
  expect(document.body.textContent).toBe(grace);
  await cleanup();

  const active = 'Базовый · до 10.12.2026';
  await render(<TariffStatus status="active" label={active} compact />);
  const label = document.querySelector('bdi');
  expect(label?.textContent).toBe(active);
  expect(label?.hasAttribute('title')).toBe(false);
});
