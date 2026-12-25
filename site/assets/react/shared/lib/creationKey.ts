/** Ключ повтора — UUIDv7: один на открытую форму, он же ID создаваемой записи. */
export function creationKey(): string {
    const time = Date.now().toString(16).padStart(12, '0');
    const uuid = crypto.randomUUID();

    return time.slice(0, 8) + '-' + time.slice(8) + '-7' + uuid.slice(15);
}
