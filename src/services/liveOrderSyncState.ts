export class LiveOrderSyncState {
  private revisions = new Map<string, number>();
  private dirty = new Set<string>();
  private writes = new Map<string, Promise<void>>();

  edit(key: string) {
    const revision = (this.revisions.get(key) ?? 0) + 1;
    this.revisions.set(key, revision);
    this.dirty.add(key);
    return revision;
  }

  saved(key: string, revision: number) {
    if (this.revisions.get(key) === revision) this.dirty.delete(key);
  }

  snapshot() {
    return { revisions: new Map(this.revisions), dirty: new Set(this.dirty) };
  }

  protectedKeys(snapshot: ReturnType<LiveOrderSyncState['snapshot']>) {
    const keys = new Set([...snapshot.dirty, ...this.dirty]);
    this.revisions.forEach((revision, key) => {
      if (snapshot.revisions.get(key) !== revision) keys.add(key);
    });
    return keys;
  }

  enqueue(key: string, write: () => Promise<void>) {
    const previous = this.writes.get(key);
    const next = previous ? previous.catch(() => {}).then(write) : Promise.resolve().then(write);
    this.writes.set(key, next);
    const cleanup = () => {
      if (this.writes.get(key) === next) this.writes.delete(key);
    };
    void next.then(cleanup, cleanup);
    return next;
  }
}
