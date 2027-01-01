import { abs, parseMinor } from '../common/money';

export function signed(value:string, digits:number): bigint | null {
    const raw = value.trim().replace(/^-/, '');
    if (/^0+([,.]0+)?$/.test(raw) && (raw.split(/[.,]/)[1]?.length ?? 0) <= digits) return 0n;
    const minor = parseMinor(raw,digits);
    return minor !== null && value.trim().startsWith('-') ? -minor : minor;
}

export function direction(delta: bigint, sameSide:boolean): 'increase' | 'decrease' {
    return (delta > 0n) !== sameSide ? 'increase' : 'decrease';
}

export function distribute(delta: bigint, inputs:string[], digits:number): bigint[] | null {
    let remaining = abs(delta);
    const amounts = [];
    for (const input of inputs.slice(0,-1)) {
        const amount = parseMinor(input,digits);
        if (amount === null || amount >= remaining) return null;
        amounts.push(amount);
        remaining -= amount;
    }
    return [...amounts,remaining];
}
