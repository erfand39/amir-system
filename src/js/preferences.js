// A blocked or full localStorage may still allow reads of stale values.
const pending = new Map();

export const preferences = {
  getItem(key) {
    if (pending.has(key)) return pending.get(key);
    try {
      return localStorage.getItem(key);
    } catch {
      return null;
    }
  },
  setItem(key, value) {
    try {
      localStorage.setItem(key, value);
      pending.delete(key);
    } catch {
      pending.set(key, String(value));
    }
  },
  removeItem(key) {
    try {
      localStorage.removeItem(key);
      pending.delete(key);
    } catch {
      pending.set(key, null);
    }
  },
};

export function readList(key) {
  try {
    const value = JSON.parse(preferences.getItem(key));
    return Array.isArray(value) ? value : [];
  } catch {
    return [];
  }
}
