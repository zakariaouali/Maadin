"use client";

import { useEffect } from "react";

/** A short success pop-up that sits above everything and goes away by itself. Tap to close it sooner. */
export function SuccessToast({ message, onClose }: { message: string; onClose: () => void }) {
  useEffect(() => {
    if (!message) return;
    const timer = setTimeout(onClose, 3500);
    return () => clearTimeout(timer);
    // onClose is a new function on every render; only a new message restarts the timer
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [message]);

  return (
    <div role="status" aria-live="polite" className="fixed inset-x-0 top-20 z-[100] flex justify-center px-4 pointer-events-none">
      {message && (
        <button type="button" onClick={onClose}
          className="pointer-events-auto flex items-center gap-3 rounded-xl border border-green-200 bg-white px-5 py-3.5 shadow-xl">
          <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-green-600 text-white">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3" aria-hidden="true">
              <path d="M20 6 9 17l-5-5" />
            </svg>
          </span>
          <span className="text-sm font-medium text-ink text-start">{message}</span>
        </button>
      )}
    </div>
  );
}
