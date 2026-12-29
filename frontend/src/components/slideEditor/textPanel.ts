import {classRegistry, Textbox} from 'fabric';

const PADDING = 16;
const RADIUS = 10;

/**
 * Text on a rounded area of its own, readable on every background image; `backgroundColor` is the area.
 * Width and height include the margin around the text, so aligning and resizing work on the visible area.
 */
export class TextPanel extends Textbox {
  static type = 'TextPanel';

  initDimensions() {
    if (!this.initialized) return;
    // The text may widen the box for a long word.
    this.withTextWidth(() => super.initDimensions());
    this.height += 2 * PADDING;
  }

  _getLeftOffset() {
    return super._getLeftOffset() + PADDING;
  }

  _getTopOffset() {
    return super._getTopOffset() + PADDING;
  }

  _getLineLeftOffset(lineIndex: number) {
    return this.withTextWidth(() => super._getLineLeftOffset(lineIndex));
  }

  _renderBackground(ctx: CanvasRenderingContext2D) {
    if (!this.backgroundColor) return;
    ctx.fillStyle = this.backgroundColor;
    ctx.beginPath();
    ctx.roundRect(-this.width / 2, -this.height / 2, this.width, this.height, RADIUS);
    ctx.fill();
    // The area casts the shadow, not also the text on it.
    this._removeShadow(ctx);
  }

  /** Fabric lays out text over the full width; meanwhile that is the width without the margin. */
  private withTextWidth<T>(layout: () => T): T {
    this.width -= 2 * PADDING;
    try {
      return layout();
    } finally {
      this.width += 2 * PADDING;
    }
  }
}

// Stored slides are read back by the name of the class.
classRegistry.setClass(TextPanel);
