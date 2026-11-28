import { DestroyRef, Directive, ElementRef, afterNextRender, inject, input } from "@angular/core";

type Watch = (visible: boolean) => void;
/** One IntersectionObserver per scroll container, shared by every tile in it. */
const observers = new WeakMap<Element, {observer: IntersectionObserver; watches: Map<Element, Watch>}>();

function observerFor(root: Element) {
  let entry = observers.get(root);
  if (!entry) {
    const watches = new Map<Element, Watch>();
    const observer = new IntersectionObserver(changes => {
      for (const change of changes) watches.get(change.target)?.(change.isIntersecting);
    }, {root});
    entry = {observer, watches};
    observers.set(root, entry);
  }
  return entry;
}

/**
 * Tells its host when it enters and leaves the scroll container `appInViewRoot`, and that it has left
 * when it is removed. A callback rather than an output, so the last "left" still arrives on destroy.
 */
@Directive({selector: "[appInView]"})
export class InViewDirective {
  readonly appInView = input.required<Watch>();
  readonly appInViewRoot = input.required<Element>();

  constructor() {
    const element = inject<ElementRef<Element>>(ElementRef).nativeElement;
    let watched: {root: Element; visible: boolean} | null = null;
    afterNextRender(() => {
      const root = this.appInViewRoot(), {observer, watches} = observerFor(root);
      watched = {root, visible: false};
      watches.set(element, visible => {
        if (!watched || watched.visible === visible) return;
        watched.visible = visible;
        this.appInView()(visible);
      });
      observer.observe(element);
    });
    inject(DestroyRef).onDestroy(() => {
      if (!watched) return;
      const entry = observers.get(watched.root);
      entry?.observer.unobserve(element);
      entry?.watches.delete(element);
      if (watched.visible) this.appInView()(false);
      watched = null;
    });
  }
}
