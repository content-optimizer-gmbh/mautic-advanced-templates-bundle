/**
 * block-copy.js — generic GrapesJS plugin for the Mautic 7 builders (GrapesJsBuilderBundle 7.2,
 * compCopyPaste.js from mautic/mautic#17590).
 *
 * Problem: in MJML mode core:copy only copies mj-section / mj-wrapper / mj-hero
 * (compCopyPaste.js, copyableTypes). With a single text, image, button or column selected,
 * Ctrl/Cmd+C copies nothing and leaves the clipboard in localStorage untouched. Ctrl/Cmd+V
 * then pastes whatever was copied last, possibly days ago in another email (localStorage
 * survives sessions; the key is "undefined" because the command reads the static
 * storage_key through `this`). Users see a foreign section appear instead of a duplicate
 * of the selected block.
 *
 * Fix, independent of templates and class names:
 *  - Copy with a section/wrapper/hero selected: the core command runs unchanged.
 *  - Copy with exactly one other copyable component selected (mj-text, mj-image,
 *    mj-button, mj-column, ...): that component is copied into this plugin's own
 *    clipboard.
 *  - Copy with nothing copyable selected: the clipboard is marked empty, so a stale entry
 *    can never be pasted.
 *  - Paste follows the marker of the last copy. A block is inserted right after the
 *    nearest component of the copied type, walking up from the selection (the selection
 *    itself or one of its ancestors). Without such an anchor nothing is inserted and a
 *    short hint is shown.
 *  - A clipboard written before this plugin existed (no marker) is ignored.
 *
 * Loading: EventListener/TwigProtectAssetsSubscriber.php adds this file to every backend
 * page; it registers in window.MauticGrapesJsPlugins. builder.service.js registers
 * CompCopyPaste after grapesjs.init(), i.e. after the plugins ran, so the commands are
 * wrapped on the editor's 'load' event.
 */
(function (root) {
  'use strict';

  var CLIP_KEY = 'mautic-block-copy:clipboard';
  var SECTION_TYPES = ['mj-section', 'mj-wrapper', 'mj-hero'];
  var NEVER_COPY = ['wrapper', 'mjml', 'mj-body', 'mj-head'];
  var HINT_MS = 3500;

  var stats = { blockCopies: 0, blockPastes: 0, sectionCopies: 0, emptied: 0, refused: 0 };

  function readClip() {
    try {
      return JSON.parse(root.localStorage.getItem(CLIP_KEY) || 'null');
    } catch (e) {
      return null;
    }
  }

  function writeClip(clip) {
    try {
      root.localStorage.setItem(CLIP_KEY, JSON.stringify(clip));
    } catch (e) {
      // Storage full or disabled: nothing sensible to do.
    }
  }

  function isMjmlMode(editor) {
    var wrapper = editor.getWrapper();
    return !!(wrapper && wrapper.findType('mj-body').length);
  }

  function isBusy(editor) {
    return !!(editor.getEditing && editor.getEditing());
  }

  function showHint(editor, text) {
    var container = editor.getContainer();
    if (!container || !root.document) return;
    var el = root.document.createElement('div');
    el.textContent = text;
    el.setAttribute('data-block-copy-hint', '1');
    el.style.cssText = 'position:absolute;left:50%;bottom:24px;transform:translateX(-50%);' +
      'z-index:100000;background:#333;color:#fff;padding:8px 14px;border-radius:4px;' +
      'font:13px/1.4 sans-serif;box-shadow:0 2px 6px rgba(0,0,0,.3);pointer-events:none';
    if (root.getComputedStyle(container).position === 'static') container.style.position = 'relative';
    container.appendChild(el);
    root.setTimeout(function () { el.remove(); }, HINT_MS);
  }

  function lang() {
    var l = (root.document && root.document.documentElement.lang) || '';
    return l.indexOf('fr') === 0 ? 'fr' : 'de';
  }

  var HINTS = {
    noAnchor: {
      de: 'Kopierten Block bitte auf einen Block derselben Art einfügen (z. B. Text auf Text).',
      fr: 'Veuillez coller le bloc copié sur un bloc du même type (p. ex. texte sur texte).',
    },
    nothing: {
      de: 'Dieser Bereich lässt sich nicht kopieren.',
      fr: 'Cette zone ne peut pas être copiée.',
    },
  };

  function hint(editor, key) {
    showHint(editor, HINTS[key][lang()]);
  }

  // Serialise a component the same way compCopyPaste.js does (JSON incl. children), plus the
  // component styles, without touching the source component.
  function serialize(component) {
    var json = JSON.parse(JSON.stringify(component));
    var attach = function (comp, node) {
      var style = comp.getStyle ? comp.getStyle() : {};
      if (style && Object.keys(style).length) node.blockCopyStyle = style;
      delete node.savedStyle;
      var kids = comp.components ? comp.components() : null;
      if (!kids || !node.components || !node.components.forEach) return;
      kids.forEach(function (child, i) {
        if (node.components[i]) attach(child, node.components[i]);
      });
    };
    attach(component, json);
    return json;
  }

  function restoreStyles(component) {
    var recurse = function (comp) {
      var saved = comp.get('blockCopyStyle');
      if (saved) {
        comp.setStyle(saved);
        comp.unset('blockCopyStyle');
      }
      if (comp.get('savedStyle')) comp.unset('savedStyle');
      comp.components().forEach(recurse);
    };
    recurse(component);
  }

  function findAnchor(selected, type) {
    var current = selected;
    while (current) {
      if (current.get('type') === type && current.collection) return current;
      current = current.parent();
    }
    return null;
  }

  function wrapCopy(editor, original) {
    return function (ed, sender, opts) {
      if (isBusy(editor)) return;
      var all = editor.getSelectedAll();
      if (!isMjmlMode(editor)) return original(ed, sender, opts);

      var sections = all.filter(function (c) {
        return c.get('copyable') !== false && SECTION_TYPES.indexOf(c.get('type')) !== -1;
      });
      if (sections.length) {
        stats.sectionCopies++;
        writeClip({ kind: 'section', at: Date.now() });
        return original(ed, sender, opts);
      }

      var single = all.length === 1 ? all[0] : null;
      if (single && single.get('copyable') !== false && NEVER_COPY.indexOf(single.get('type')) === -1) {
        stats.blockCopies++;
        writeClip({ kind: 'block', type: single.get('type'), json: serialize(single), at: Date.now() });
        return;
      }

      stats.emptied++;
      writeClip({ kind: 'none', at: Date.now() });
      if (all.length) hint(editor, 'nothing');
    };
  }

  function wrapPaste(editor, original) {
    return function (ed, sender, opts) {
      if (isBusy(editor)) return;
      if (!isMjmlMode(editor)) return original(ed, sender, opts);

      var clip = readClip();
      if (!clip || clip.kind === 'none') return;
      if (clip.kind === 'section') return original(ed, sender, opts);
      if (clip.kind !== 'block' || !clip.json) return;

      var all = editor.getSelectedAll();
      if (all.length !== 1) return;
      var anchor = findAnchor(all[0], clip.type);
      if (!anchor) {
        stats.refused++;
        hint(editor, 'noAnchor');
        return;
      }

      var added = anchor.collection.add(JSON.parse(JSON.stringify(clip.json)), { at: anchor.index() + 1 });
      var list = Array.isArray(added) ? added : [added];
      list.forEach(function (comp) {
        restoreStyles(comp);
        editor.trigger('component:paste', comp);
      });
      stats.blockPastes++;
      if (list[0]) editor.select(list[0]);
    };
  }

  function install(editor) {
    var commands = editor.Commands;
    var copy = commands.get('core:copy');
    var paste = commands.get('core:paste');
    if (!copy || !paste || copy.__blockCopy) return;

    var copyRun = copy.run.bind(copy);
    var pasteRun = paste.run.bind(paste);
    commands.add('core:copy', { run: wrapCopy(editor, copyRun), __blockCopy: true });
    commands.add('core:paste', { run: wrapPaste(editor, pasteRun), __blockCopy: true });
  }

  root.blockCopyPlugin = function (editor) {
    editor.on('load', function () { install(editor); });
  };
  root.blockCopyPlugin.stats = stats;
  root.blockCopyPlugin.clipboardKey = CLIP_KEY;
})(window);

window.MauticGrapesJsPlugins = window.MauticGrapesJsPlugins || [];
if (!window.MauticGrapesJsPlugins.some(function (p) { return p && p.name === 'block-copy'; })) {
  window.MauticGrapesJsPlugins.push({ name: 'block-copy', plugin: window.blockCopyPlugin });
}
