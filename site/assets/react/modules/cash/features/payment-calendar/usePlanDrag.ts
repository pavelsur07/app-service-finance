import { useEffect, useRef, useState } from 'react';
import type { ButtonHTMLAttributes, PointerEvent as ReactPointerEvent } from 'react';
import { monday, shift } from './calendar';
import type { Plan } from './calendar';
import { canDrag, dropDate } from './drag';
import type { Drag } from './drag.types';

export type DragBindings = (plan: Plan) => ButtonHTMLAttributes<HTMLButtonElement>;
interface Gesture {
    drag?: Drag;
    bind: DragBindings;
    cancel: () => void;
}
const holdTime = 400;
const step = 56;

// До долгого нажатия браузер сам обрабатывает прокрутку.
export function usePlanDrag(today: string, week: boolean, write: boolean): Gesture {
    const [drag, setDrag] = useState<Drag>();
    const stop = useRef<() => void>();
    const active = useRef(false);
    const cancel = () => {
        stop.current?.();
        setDrag(undefined);
    };
    useEffect(() => {
        function touch(e: TouchEvent) {
            if (active.current && e.cancelable) e.preventDefault();
        }
        document.addEventListener('touchmove', touch, { passive: false });
        return () => {
            document.removeEventListener('touchmove', touch);
            stop.current?.();
        };
    }, []);
    function start(event: ReactPointerEvent<HTMLButtonElement>, plan: Plan) {
        if (!event.isPrimary || event.button !== 0 || drag || stop.current) return;
        const source = event.currentTarget;
        const grid = source.closest<HTMLElement>('.vf-cal-scroll');
        const heads = Array.from(grid?.querySelectorAll<HTMLElement>('.vf-cal-head') ?? []);
        const { pointerId, clientX: left, clientY: top } = event;
        const touch = event.pointerType === 'touch';
        let x = left,
            y = top,
            frame = 0,
            lastTick = 0,
            offset = 0;
        let hold: number | undefined;
        let current: Drag | undefined;
        const stride = week ? 7 : 1;
        const origin = week ? monday(plan.date) : plan.date;
        const controller = new AbortController();
        const options = { signal: controller.signal };
        const limits = () => {
            const rect = grid?.getBoundingClientRect();
            return {
                min: (rect?.left ?? 0) + (grid?.querySelector('.vf-cal-lab')?.getBoundingClientRect().width ?? 0),
                max: rect?.right ?? innerWidth,
            };
        };
        function locate() {
            const { min, max } = limits();
            const inside = x >= min && x < max && y >= 0 && y < innerHeight;
            let column: string | undefined;
            let strip: string[] | undefined;
            if (grid) {
                const rect = grid.getBoundingClientRect();
                if (inside && y >= rect.top && y <= rect.bottom) {
                    column = heads.find((el) => {
                        const box = el.getBoundingClientRect();
                        return x >= box.left && x < box.right;
                    })?.dataset.from;
                }
            } else {
                const index = offset + Math.round((x - left) / step);
                if (inside) column = shift(origin, index * stride);
                strip = Array.from({ length: 5 }, (_, i) => shift(plan.date, (index + i - 2) * stride));
            }
            const date = column ? dropDate(plan.date, column, week, today) : null;
            current = { plan, date, x, y: top, released: false, strip };
            setDrag(current);
        }
        function scroll(time: number) {
            const { min, max } = limits();
            const dir = x < min - 24 || x > max + 24 ? 0 : x < min + 28 ? -1 : x > max - 28 ? 1 : 0;
            if (dir && time - lastTick > (grid ? 16 : 440)) {
                if (grid) {
                    const old = grid.scrollLeft;
                    grid.scrollLeft += dir * 9;
                    if (old !== grid.scrollLeft) locate();
                } else if (Math.abs(x - left) > 16) {
                    offset += dir;
                    locate();
                }
                lastTick = time;
            }
            frame = requestAnimationFrame(scroll);
        }
        function begin() {
            active.current = true;
            if (!source.hasPointerCapture(pointerId) && source.isConnected) source.setPointerCapture(pointerId);
            locate();
            lastTick = performance.now();
            frame = requestAnimationFrame(scroll);
        }
        function move(e: PointerEvent) {
            if (e.pointerId !== pointerId) return;
            x = e.clientX;
            y = e.clientY;
            if (!active.current) {
                if (Math.hypot(x - left, y - top) < 6) return;
                if (touch || Math.abs(x - left) < Math.abs(y - top)) {
                    finish();
                    return;
                }
                begin();
            } else locate();
        }
        function finish() {
            controller.abort();
            window.clearTimeout(hold);
            cancelAnimationFrame(frame);
            if (active.current) {
                // После отпускания браузер может отправить click и открыть карточку.
                const block = (e: MouseEvent) => {
                    if (e.detail !== 0) {
                        e.preventDefault();
                        e.stopPropagation();
                    }
                };
                source.addEventListener('click', block, { capture: true, once: true });
                window.setTimeout(() => source.removeEventListener('click', block, true), 400);
            }
            active.current = false;
            stop.current = undefined;
        }
        function release(e: PointerEvent) {
            if (e.pointerId !== pointerId) return;
            if (active.current) {
                x = e.clientX;
                y = e.clientY;
                locate();
            }
            finish();
            setDrag(current?.date ? { ...current, released: true } : undefined);
        }
        stop.current = finish;
        window.addEventListener(
            'pointerdown',
            (e) => {
                if (e.pointerId !== pointerId) cancel();
            },
            options,
        );
        window.addEventListener('pointermove', move, options);
        window.addEventListener('pointerup', release, options);
        window.addEventListener('pointercancel', cancel, options);
        window.addEventListener('blur', cancel, options);
        window.addEventListener(
            'keydown',
            (e) => {
                if (e.key === 'Escape') cancel();
            },
            options,
        );
        if (touch) hold = window.setTimeout(begin, holdTime);
    }
    const bind: DragBindings = (plan) =>
        canDrag(plan, write)
            ? {
                  onPointerDown: (e) => start(e, plan),
                  onContextMenu: (e) => {
                      if (stop.current) e.preventDefault();
                  },
                  'aria-grabbed': drag?.plan.id === plan.id,
              }
            : {};
    return { drag, bind, cancel };
}
