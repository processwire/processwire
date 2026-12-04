/*!
 * jQuery UI Touch Punch 0.2.3
 *
 * Copyright 2011–2014, Dave Furfero
 * Dual licensed under the MIT or GPL Version 2 licenses.
 *
 * Depends:
 *  jquery.ui.widget.js
 *  jquery.ui.mouse.js
 *
 * Modified for ProcessWire: a touch that moves less than tapThreshold pixels is still
 * a tap and is followed by a click. Without this, the small finger movement present
 * in most taps on real devices prevented the click, so items in sortable lists could
 * not be tapped (processwire/processwire-issues#1309).
 */
(function($) {

	$.support.touch = 'ontouchend' in document;

	if(!$.support.touch) return;

	var mouseProto = $.ui.mouse.prototype,
		_mouseInit = mouseProto._mouseInit,
		_mouseDestroy = mouseProto._mouseDestroy,
		tapThreshold = 10, // max pixels a touch may move and still be a tap
		touchHandled;

	function simulateMouseEvent(event, simulatedType) {
		if(event.originalEvent.touches.length > 1) return;
		event.preventDefault();
		var touch = event.originalEvent.changedTouches[0],
			simulatedEvent = document.createEvent('MouseEvents');
		simulatedEvent.initMouseEvent(simulatedType, true, true, window, 1, touch.screenX, touch.screenY,
			touch.clientX, touch.clientY, false, false, false, false, 0, null);
		event.target.dispatchEvent(simulatedEvent);
	}

	mouseProto._touchStart = function(event) {
		var self = this, touch = event.originalEvent.changedTouches[0];
		if(touchHandled || !self._mouseCapture(touch)) return;
		touchHandled = true;
		self._touchMoved = false;
		self._touchStartX = touch.clientX;
		self._touchStartY = touch.clientY;
		simulateMouseEvent(event, 'mouseover');
		simulateMouseEvent(event, 'mousemove');
		simulateMouseEvent(event, 'mousedown');
	};

	mouseProto._touchMove = function(event) {
		if(!touchHandled) return;
		var touch = event.originalEvent.changedTouches[0];
		if(!this._touchMoved) {
			var dx = Math.abs(touch.clientX - this._touchStartX),
				dy = Math.abs(touch.clientY - this._touchStartY);
			if(dx < tapThreshold && dy < tapThreshold) {
				event.preventDefault();
				return; // still a tap
			}
		}
		this._touchMoved = true;
		simulateMouseEvent(event, 'mousemove');
	};

	mouseProto._touchEnd = function(event) {
		if(!touchHandled) return;
		simulateMouseEvent(event, 'mouseup');
		simulateMouseEvent(event, 'mouseout');
		if(!this._touchMoved) simulateMouseEvent(event, 'click');
		touchHandled = false;
	};

	mouseProto._mouseInit = function() {
		var self = this;
		self.element.bind({
			touchstart: $.proxy(self, '_touchStart'),
			touchmove: $.proxy(self, '_touchMove'),
			touchend: $.proxy(self, '_touchEnd')
		});
		_mouseInit.call(self);
	};

	mouseProto._mouseDestroy = function() {
		var self = this;
		self.element.unbind({
			touchstart: $.proxy(self, '_touchStart'),
			touchmove: $.proxy(self, '_touchMove'),
			touchend: $.proxy(self, '_touchEnd')
		});
		_mouseDestroy.call(self);
	};

})(jQuery);
