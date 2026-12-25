//! Explicit, one-shot Linux AT-SPI selected-text capture.
//!
//! This module deliberately creates no listener, subscription, polling loop,
//! clipboard access, or synthetic input. Selected text is read only by an
//! explicit note action. Toolbar pointer entry may prime a short-lived opaque
//! focus identity; that lookup reads no names, document attributes or text.

use std::{
    collections::VecDeque,
    future::Future,
    time::{Duration, Instant},
};

use crate::capture::{MAX_CAPTURE_BYTES, validate_capture_text};
use zeroize::Zeroizing;

const ACCESSIBLE_INTERFACE: &str = "org.a11y.atspi.Accessible";
const TEXT_INTERFACE: &str = "org.a11y.atspi.Text";
const DOCUMENT_INTERFACE: &str = "org.a11y.atspi.Document";
const HYPERTEXT_INTERFACE: &str = "org.a11y.atspi.Hypertext";
const HYPERLINK_INTERFACE: &str = "org.a11y.atspi.Hyperlink";
const MAX_EMBEDDED_SELECTION_OBJECTS: usize = 32;
const COLLECTION_INTERFACE: &str = "org.a11y.atspi.Collection";
const A11Y_BUS_INTERFACE: &str = "org.a11y.Bus";
const A11Y_BUS_NAME: &str = "org.a11y.Bus";
const A11Y_BUS_PATH: &str = "/org/a11y/bus";
const DBUS_PROPERTIES_INTERFACE: &str = "org.freedesktop.DBus.Properties";
const REGISTRY_NAME: &str = "org.a11y.atspi.Registry";
const REGISTRY_ACCESSIBLE_ROOT_PATH: &str = "/org/a11y/atspi/accessible/root";

/// Bounds make this explicit shortcut a small lookup, not an accessibility
/// tree scanner. The character cap is intentionally stricter than the 64 KiB
/// capture limit because UTF-8 can use four bytes per scalar value.
pub(crate) const MAX_ACCESSIBILITY_NODES: usize = 96;
// KWrite's editor sits eleven levels below its application root. Retain the
// global node/time caps while admitting ordinary nested Qt/office documents.
pub(crate) const MAX_ACCESSIBILITY_DEPTH: usize = 16;
/// From the focused text up to its window, a single path. The text of a PDF
/// sits eighteen levels deep in Chrome.
const MAX_ACCESSIBILITY_ANCESTORS: usize = 32;
/// The viewer Chromium browsers show a PDF in. Its page has this address, and
/// the page around it that of the PDF.
const CHROMIUM_PDF_VIEWER: &str = "chrome-extension://mhjfbmdgcfjbbpaeojofohoefgiehjai/";
pub(crate) const MAX_ACCESSIBILITY_APPLICATIONS: usize = 64;
pub(crate) const MAX_ACCESSIBILITY_CHILDREN_PER_NODE: usize = 64;
pub(crate) const MAX_ACCESSIBILITY_SELECTION_CHARS: i32 = (MAX_CAPTURE_BYTES / 4) as i32;
const MAX_ACCESSIBILITY_METADATA_BYTES: usize = 4 * 1024;
const MAX_ACCESSIBILITY_ROUTING_BYTES: usize = 4 * 1024;
const MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES: usize = MAX_ACCESSIBILITY_ROUTING_BYTES * 2 + 64;
const MAX_ACCESSIBILITY_STATE_WORDS: usize = 8;
const MAX_ACCESSIBILITY_STATE_REPLY_BODY_BYTES: usize = 64;
const MAX_ACCESSIBILITY_INTERFACES: usize = 64;
const MAX_ACCESSIBILITY_INTERFACE_NAME_BYTES: usize = 256;
const MAX_ACCESSIBILITY_INTERFACES_REPLY_BODY_BYTES: usize = 20 * 1024;
const MAX_ACCESSIBILITY_DOCUMENT_SELECTIONS: usize = 4;
const MAX_ACCESSIBILITY_DOCUMENT_REPLY_BODY_BYTES: usize = 24 * 1024;
const MAX_ACCESSIBILITY_METADATA_REPLY_BODY_BYTES: usize = MAX_ACCESSIBILITY_METADATA_BYTES + 8;
// `Text.GetText` returns one D-Bus `s`: a u32 byte length, UTF-8 bytes, and a
// trailing NUL. Eight bytes admits the exact 64 KiB capture limit with a small
// protocol/alignment allowance, while rejecting a hostile reply *before* zbus
// deserializes it into a Rust `String`.
const MAX_ACCESSIBILITY_TEXT_REPLY_BODY_BYTES: usize = MAX_CAPTURE_BYTES + 8;
const ACCESSIBILITY_TOTAL_BUDGET: Duration = Duration::from_millis(650);
const ACCESSIBILITY_CALL_TIMEOUT: Duration = Duration::from_millis(80);
const ATSPI_STATE_ACTIVE: usize = 1;
const ATSPI_STATE_FOCUSED: usize = 12;
const ATSPI_ROLE_PASSWORD_TEXT: u32 = 40;
const ATSPI_ROLES_MENU: [u32; 3] = [33, 34, 41];

#[derive(Clone, Debug, Eq, PartialEq)]
pub(crate) struct AccessibleNode {
    /// These are transient D-Bus routing values. They are deliberately never
    /// copied into a source observation, envelope, receipt, or delivery body.
    destination: String,
    path: String,
}

impl AccessibleNode {
    #[cfg(test)]
    fn test(id: &str) -> Self {
        Self {
            destination: "org.example.Test".to_owned(),
            path: format!("/org/example/{id}"),
        }
    }
}

#[derive(Clone, Debug, Eq, PartialEq)]
struct SelectionRange {
    node: AccessibleNode,
    start: i32,
    end: i32,
    origin: SelectionOrigin,
}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
enum SelectionOrigin {
    Text,
    Document,
}

#[derive(Clone, Debug, Eq, PartialEq)]
pub(crate) struct VerifiedAccessibilitySelection {
    /// The final verified copy remains zeroizing until the durable spool
    /// transaction consumes it. This also covers a future persistence panic or
    /// early return outside the direct AT-SPI reader.
    pub text: Zeroizing<String>,
    pub application: Option<String>,
    pub window: Option<String>,
    pub document_title: Option<String>,
    pub document_uri: Option<String>,
}

/// The read result is split so callers cannot accidentally persist an
/// unavailable result's context. `Exact` is the only state carrying text.
#[derive(Clone, Debug, Eq, PartialEq)]
pub(crate) enum AccessibilitySelectionResult {
    Exact(VerifiedAccessibilitySelection),
    Unavailable,
    Empty,
    Oversize,
    Secure,
    Changed,
}

#[derive(Clone, Debug, Eq, PartialEq)]
struct DocumentSelection {
    start_node: AccessibleNode,
    start: i32,
    end_node: AccessibleNode,
    end: i32,
}

/// The narrow seam allows deterministic unit tests and keeps zbus details out
/// of selection policy. Implementations must make only direct method calls;
/// no event subscription belongs in this trait.
trait AtspiSelectionProxy {
    fn desktop_roots(&mut self) -> Result<Vec<AccessibleNode>, ()>;
    fn state_words(&mut self, node: &AccessibleNode) -> Result<Vec<u32>, ()>;
    fn child_count(&mut self, node: &AccessibleNode) -> Result<i32, ()>;
    fn process_id(&mut self, application: &AccessibleNode) -> Result<u32, ()>;
    fn child_at(&mut self, node: &AccessibleNode, index: i32) -> Result<AccessibleNode, ()>;
    fn role(&mut self, node: &AccessibleNode) -> Result<u32, ()>;
    fn interfaces(&mut self, node: &AccessibleNode) -> Result<Vec<String>, ()>;
    fn text_selection_count(&mut self, node: &AccessibleNode) -> Result<i32, ()>;
    fn text_selection(&mut self, node: &AccessibleNode, index: i32) -> Result<(i32, i32), ()>;
    fn text(&mut self, node: &AccessibleNode, start: i32, end: i32) -> Result<String, ()>;
    /// `Ok(None)` means the optional Document method is not implemented or
    /// is unavailable. A text-interface probe may still be exact.
    fn document_selections(
        &mut self,
        node: &AccessibleNode,
    ) -> Result<Option<Vec<DocumentSelection>>, ()>;
    fn exposed_name(&mut self, node: &AccessibleNode) -> Result<Option<String>, ()>;
    fn document_attributes(&mut self, node: &AccessibleNode) -> Result<Vec<(String, String)>, ()>;
    /// Optional server-side focused-Text lookup, scoped to the active window.
    /// Two results detect ambiguity; no full client-side application scan.
    fn focused_text_candidates(
        &mut self,
        _window: &AccessibleNode,
        _deadline: Instant,
    ) -> Result<Option<Vec<AccessibleNode>>, ()> {
        Ok(None)
    }
    /// Resolve only the embedded object occupying this exact selected character.
    /// Implementations verify the link range and single anchor, never its URI.
    fn embedded_text_object(
        &mut self,
        _node: &AccessibleNode,
        _offset: i32,
        _deadline: Instant,
    ) -> Result<AccessibleNode, ()> {
        Err(())
    }
    fn parent(&mut self, _node: &AccessibleNode) -> Result<AccessibleNode, ()> {
        Err(())
    }
}

#[derive(Clone)]
struct FocusedContext {
    node: AccessibleNode,
    application: AccessibleNode,
    window: AccessibleNode,
    ancestors: Vec<AccessibleNode>,
}

#[derive(Debug)]
enum FocusLookupFailure {
    Unavailable,
    Unverified,
}

/// Only an anchor that was seen elsewhere has changed, which stops the review
/// fallback. One that could not be looked up says nothing.
impl From<FocusLookupFailure> for AccessibilitySelectionResult {
    fn from(failure: FocusLookupFailure) -> Self {
        match failure {
            FocusLookupFailure::Unavailable => Self::Unavailable,
            FocusLookupFailure::Unverified => Self::Changed,
        }
    }
}

impl From<()> for FocusLookupFailure {
    fn from(_: ()) -> Self {
        Self::Unavailable
    }
}

/// A call that starts near the total deadline still has its own timeout. Do
/// not begin it unless the entire bounded call budget remains.
fn call_budget_remaining(deadline: Instant) -> bool {
    deadline.saturating_duration_since(Instant::now()) >= ACCESSIBILITY_CALL_TIMEOUT
}

/// Bound D-Bus socket setup and SASL authentication as well as method calls.
/// Cancelling the async future drops its in-progress socket/auth state instead
/// of leaving a background connection thread behind after the gesture expires.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn establish_connection_within_deadline<T, F>(deadline: Instant, establish: F) -> Result<T, ()>
where
    F: Future<Output = Result<T, ()>>,
{
    let remaining = deadline.checked_duration_since(Instant::now()).ok_or(())?;
    zbus::block_on(futures_lite::future::or(establish, async move {
        async_io::Timer::after(remaining).await;
        Err(())
    }))
}

fn state_is_focused(words: &[u32]) -> bool {
    let word = ATSPI_STATE_FOCUSED / 32;
    let bit = ATSPI_STATE_FOCUSED % 32;
    words
        .get(word)
        .is_some_and(|value| value & (1_u32 << bit) != 0)
}

fn state_is_active(words: &[u32]) -> bool {
    let word = ATSPI_STATE_ACTIVE / 32;
    let bit = ATSPI_STATE_ACTIVE % 32;
    words
        .get(word)
        .is_some_and(|value| value & (1_u32 << bit) != 0)
}

fn find_focused_descendant<P: AtspiSelectionProxy>(
    proxy: &mut P,
    root: AccessibleNode,
    deadline: Instant,
    visited: &mut usize,
) -> Result<Option<(AccessibleNode, Vec<AccessibleNode>)>, ()> {
    let mut queue = VecDeque::new();
    queue.push_back((root, Vec::new()));

    // Content often follows toolbar children (Firefox's content panel was
    // child 29 of 31). Visit later/deeper children first, retaining the same
    // global node/deadline budget and accepting only a focused Text object.
    while let Some((node, ancestors)) = queue.pop_back() {
        let depth = ancestors.len();
        if !call_budget_remaining(deadline) || *visited >= MAX_ACCESSIBILITY_NODES {
            return Err(());
        }
        *visited += 1;
        if ATSPI_ROLES_MENU.contains(&proxy.role(&node)?) {
            continue;
        }
        if !call_budget_remaining(deadline) {
            return Err(());
        }
        let focused = state_is_focused(&proxy.state_words(&node)?);
        if !call_budget_remaining(deadline) {
            return Err(());
        }
        // The registry does not offer GetFocusedObject. Restrict the first
        // matching node to Text so an unrelated focused control cannot cause
        // us to accept or attempt to read another accessible object.
        if focused
            && proxy
                .interfaces(&node)?
                .iter()
                .any(|interface| interface == TEXT_INTERFACE)
        {
            return Ok(Some((node, ancestors)));
        }
        if depth >= MAX_ACCESSIBILITY_DEPTH {
            continue;
        }
        if !call_budget_remaining(deadline) {
            return Err(());
        }
        let child_count = proxy.child_count(&node)?;
        if child_count < 0 {
            return Err(());
        }
        let child_count = usize::try_from(child_count).map_err(|_| ())?;
        for index in 0..child_count.min(MAX_ACCESSIBILITY_CHILDREN_PER_NODE) {
            if *visited + queue.len() >= MAX_ACCESSIBILITY_NODES {
                break;
            }
            if !call_budget_remaining(deadline) {
                return Err(());
            }
            let mut child_ancestors = ancestors.clone();
            child_ancestors.push(node.clone());
            queue.push_back((
                proxy.child_at(&node, i32::try_from(index).map_err(|_| ())?)?,
                child_ancestors,
            ));
        }
    }
    Ok(None)
}

/// Several applications can claim an active window at once: a browser in the
/// background or an on-screen keyboard keeps the state for days. `owner` is the
/// process whose window the compositor has in front; no other one is asked.
fn find_focused_node<P: AtspiSelectionProxy>(
    proxy: &mut P,
    owner: Option<u32>,
    deadline: Instant,
) -> Result<Option<FocusedContext>, FocusLookupFailure> {
    if !call_budget_remaining(deadline) {
        return Err(FocusLookupFailure::Unavailable);
    }
    let mut visited = 0_usize;

    // AT-SPI's desktop root contains applications, not the focused text node.
    // A flat breadth-first scan can spend the complete gesture budget on old
    // applications before it reaches the active one (and used to omit every
    // application after child 16). Applications are registry-ordered, so scan
    // them newest-first, find the one active top-level window, and traverse
    // only that window's bounded subtree. This remains a one-shot query and
    // shares the same global node/deadline budget.
    for desktop in proxy.desktop_roots()? {
        if !call_budget_remaining(deadline) || visited >= MAX_ACCESSIBILITY_NODES {
            return Err(FocusLookupFailure::Unavailable);
        }
        visited += 1;
        let application_count = proxy.child_count(&desktop)?;
        if application_count < 0 {
            return Err(FocusLookupFailure::Unavailable);
        }
        let application_count = usize::try_from(application_count).map_err(|_| ())?;
        let first_application = application_count.saturating_sub(MAX_ACCESSIBILITY_APPLICATIONS);
        for application_index in (first_application..application_count).rev() {
            if !call_budget_remaining(deadline) || visited >= MAX_ACCESSIBILITY_NODES {
                return Err(FocusLookupFailure::Unavailable);
            }
            let application =
                proxy.child_at(&desktop, i32::try_from(application_index).map_err(|_| ())?)?;
            if owner.is_some_and(|owner| proxy.process_id(&application) != Ok(owner)) {
                continue;
            }
            visited += 1;
            let window_count = proxy.child_count(&application)?;
            if window_count < 0 {
                return Err(FocusLookupFailure::Unavailable);
            }
            let window_count = usize::try_from(window_count).map_err(|_| ())?;
            let first_window = window_count.saturating_sub(MAX_ACCESSIBILITY_CHILDREN_PER_NODE);
            for window_index in (first_window..window_count).rev() {
                if !call_budget_remaining(deadline) || visited >= MAX_ACCESSIBILITY_NODES {
                    return Err(FocusLookupFailure::Unavailable);
                }
                let window =
                    proxy.child_at(&application, i32::try_from(window_index).map_err(|_| ())?)?;
                visited += 1;
                if state_is_active(&proxy.state_words(&window)?) {
                    #[cfg(feature = "native-fixture")]
                    eprintln!(
                        "[fixture] accessibility active window: {visited} nodes, {} ms remaining",
                        deadline
                            .saturating_duration_since(Instant::now())
                            .as_millis()
                    );
                    if let Ok(Some(candidates)) = proxy.focused_text_candidates(&window, deadline) {
                        #[cfg(feature = "native-fixture")]
                        eprintln!(
                            "[fixture] accessibility focused matches: {}, {} ms remaining",
                            candidates.len(),
                            deadline
                                .saturating_duration_since(Instant::now())
                                .as_millis()
                        );
                        if candidates.len() > 1 {
                            return Err(FocusLookupFailure::Unverified);
                        }
                        if let Some(candidate) = candidates.into_iter().next() {
                            let ancestors = validate_focus_path(
                                proxy,
                                &candidate,
                                &window,
                                deadline,
                                &mut visited,
                                true,
                            )
                            .map_err(|failure| {
                                if call_budget_remaining(deadline) {
                                    FocusLookupFailure::Unverified
                                } else {
                                    failure
                                }
                            })?;
                            return Ok(Some(FocusedContext {
                                node: candidate,
                                application,
                                window,
                                ancestors,
                            }));
                        }
                    }
                    return Ok(find_focused_descendant(
                        proxy,
                        window.clone(),
                        deadline,
                        &mut visited,
                    )?
                    .map(|(node, ancestors)| FocusedContext {
                        node,
                        application,
                        window,
                        ancestors,
                    }));
                }
            }
        }
    }
    Ok(None)
}

/// A Collection reply is only a hint until the same focused Text object is
/// proven to descend from this active window. This also recovers the real
/// document ancestor path for optional app/URL metadata.
fn validate_focus_path<P: AtspiSelectionProxy>(
    proxy: &mut P,
    candidate: &AccessibleNode,
    window: &AccessibleNode,
    deadline: Instant,
    visited: &mut usize,
    require_focus: bool,
) -> Result<Vec<AccessibleNode>, FocusLookupFailure> {
    use FocusLookupFailure::{Unavailable, Unverified};
    if !call_budget_remaining(deadline) {
        return Err(Unavailable);
    }
    if require_focus && !state_is_focused(&proxy.state_words(candidate)?) {
        return Err(Unverified);
    }
    if !call_budget_remaining(deadline) {
        return Err(Unavailable);
    }
    if !proxy
        .interfaces(candidate)?
        .iter()
        .any(|value| value == TEXT_INTERFACE)
    {
        return Err(Unverified);
    }
    let mut current = candidate.clone();
    let mut ancestors = Vec::new();
    for _ in 0..MAX_ACCESSIBILITY_ANCESTORS {
        if !call_budget_remaining(deadline) || *visited >= MAX_ACCESSIBILITY_NODES {
            return Err(Unavailable);
        }
        *visited += 1;
        let parent = proxy.parent(&current)?;
        if parent == current || ancestors.contains(&parent) {
            return Err(Unverified);
        }
        ancestors.push(parent.clone());
        if parent == *window {
            ancestors.reverse();
            return Ok(ancestors);
        }
        current = parent;
    }
    Err(Unverified)
}

/// The remembered text must still belong to the same window of the same application.
fn validate_anchor<P: AtspiSelectionProxy>(
    proxy: &mut P,
    node: &AccessibleNode,
    window: &AccessibleNode,
    application: &AccessibleNode,
    deadline: Instant,
) -> Result<(), FocusLookupFailure> {
    if !call_budget_remaining(deadline) {
        return Err(FocusLookupFailure::Unavailable);
    }
    if proxy.parent(window)? != *application {
        return Err(FocusLookupFailure::Unverified);
    }
    validate_focus_path(proxy, node, window, deadline, &mut 0, false).map(|_| ())
}

/// The window and the text in it must still have the focus.
fn validate_foreground<P: AtspiSelectionProxy>(
    proxy: &mut P,
    node: &AccessibleNode,
    window: &AccessibleNode,
    deadline: Instant,
) -> Result<(), FocusLookupFailure> {
    if !call_budget_remaining(deadline) {
        return Err(FocusLookupFailure::Unavailable);
    }
    if !state_is_active(&proxy.state_words(window)?) {
        return Err(FocusLookupFailure::Unverified);
    }
    if !call_budget_remaining(deadline) {
        return Err(FocusLookupFailure::Unavailable);
    }
    if !state_is_focused(&proxy.state_words(node)?) {
        return Err(FocusLookupFailure::Unverified);
    }
    Ok(())
}

fn validate_range(start: i32, end: i32) -> Result<(), AccessibilitySelectionResult> {
    if start < 0 || end < 0 || end <= start {
        return Err(AccessibilitySelectionResult::Empty);
    }
    if end - start > MAX_ACCESSIBILITY_SELECTION_CHARS {
        return Err(AccessibilitySelectionResult::Oversize);
    }
    Ok(())
}

fn document_range<P: AtspiSelectionProxy>(
    proxy: &mut P,
    focus: &AccessibleNode,
    deadline: Instant,
) -> Result<Option<SelectionRange>, AccessibilitySelectionResult> {
    if !call_budget_remaining(deadline) {
        return Err(AccessibilitySelectionResult::Unavailable);
    }
    let interfaces = proxy
        .interfaces(focus)
        .map_err(|_| AccessibilitySelectionResult::Unavailable)?;
    if !interfaces
        .iter()
        .any(|interface| interface == DOCUMENT_INTERFACE)
    {
        return Ok(None);
    }
    if !call_budget_remaining(deadline) {
        return Err(AccessibilitySelectionResult::Unavailable);
    }
    let Some(selections) = proxy
        .document_selections(focus)
        .map_err(|_| AccessibilitySelectionResult::Unavailable)?
    else {
        return Ok(None);
    };
    if selections.is_empty() {
        return Ok(None);
    }
    if selections.len() != 1 {
        return Err(AccessibilitySelectionResult::Unavailable);
    }
    let selection = selections.into_iter().next().expect("one selection");
    // Cross-object document selections require a tree-order proof and text
    // concatenation policy. Neither is safe to guess in this first slice, so
    // use Document only for its fully explicit same-text-object form.
    if selection.start_node != selection.end_node {
        return Ok(None);
    }
    validate_range(selection.start, selection.end)?;
    Ok(Some(SelectionRange {
        node: selection.start_node,
        start: selection.start,
        end: selection.end,
        origin: SelectionOrigin::Document,
    }))
}

fn text_range<P: AtspiSelectionProxy>(
    proxy: &mut P,
    focus: &AccessibleNode,
    deadline: Instant,
) -> Result<SelectionRange, AccessibilitySelectionResult> {
    if !call_budget_remaining(deadline) {
        return Err(AccessibilitySelectionResult::Unavailable);
    }
    let count = proxy
        .text_selection_count(focus)
        .map_err(|_| AccessibilitySelectionResult::Unavailable)?;
    if count == 0 {
        return Err(AccessibilitySelectionResult::Empty);
    }
    if count != 1 {
        return Err(AccessibilitySelectionResult::Unavailable);
    }
    if !call_budget_remaining(deadline) {
        return Err(AccessibilitySelectionResult::Unavailable);
    }
    let (start, end) = proxy
        .text_selection(focus, 0)
        .map_err(|_| AccessibilitySelectionResult::Unavailable)?;
    validate_range(start, end)?;
    Ok(SelectionRange {
        node: focus.clone(),
        start,
        end,
        origin: SelectionOrigin::Text,
    })
}

fn selection_snapshot<P: AtspiSelectionProxy>(
    proxy: &mut P,
    focus: &AccessibleNode,
    deadline: Instant,
) -> Result<SelectionRange, AccessibilitySelectionResult> {
    if let Some(range) = document_range(proxy, focus, deadline)? {
        return Ok(range);
    }
    text_range(proxy, focus, deadline)
}

fn optional_exposed_name(value: Option<String>) -> Option<String> {
    value.filter(|candidate| {
        !candidate.is_empty() && candidate.len() <= 1024 && bounded_metadata_text(candidate)
    })
}

fn observed_document_uri(value: &str) -> Option<String> {
    if value.len() > 2048 || value.chars().any(char::is_control) {
        return None;
    }
    let uri = url::Url::parse(value).ok()?;
    if !uri.username().is_empty() || uri.password().is_some() {
        return None;
    }
    matches!(uri.scheme(), "https" | "http" | "file").then(|| value.to_owned())
}

/// The title and address of the document on this path, nearest first. No other
/// accessible object and no window title becomes a document identity.
///
/// Chromium calls every element a document. Those of a page repeat its address,
/// and the outermost of them has the title.
fn document_of<'a, P: AtspiSelectionProxy>(
    proxy: &mut P,
    path: impl Iterator<Item = &'a AccessibleNode>,
    deadline: Instant,
) -> (Option<String>, Option<String>) {
    let mut title = None;
    let mut address: Option<String> = None;
    let mut nearest = true;
    for node in path {
        if !call_budget_remaining(deadline) {
            break;
        }
        let is_document = proxy
            .interfaces(node)
            .unwrap_or_default()
            .iter()
            .any(|value| value == DOCUMENT_INTERFACE);
        if !is_document {
            if address.is_some() {
                break;
            }
            continue;
        }
        if !call_budget_remaining(deadline) {
            break;
        }
        let mut own_title = None;
        let mut own_address = String::new();
        let attributes = proxy.document_attributes(node);
        let unanswered = attributes.is_err();
        for (key, value) in attributes.unwrap_or_default() {
            match key.to_ascii_lowercase().as_str() {
                "title" | "doc-title" => own_title = optional_exposed_name(Some(value)),
                "uri" | "url" | "docurl" | "doc-url" => own_address = value,
                _ => {}
            }
        }
        let without_address =
            !unanswered && (own_address.is_empty() || own_address.starts_with(CHROMIUM_PDF_VIEWER));
        let observed = observed_document_uri(&own_address);
        if address.is_some() && observed != address {
            break;
        }
        if nearest || observed.is_some() {
            if own_title.is_none() && call_budget_remaining(deadline) {
                own_title = proxy
                    .exposed_name(node)
                    .ok()
                    .flatten()
                    .and_then(|name| optional_exposed_name(Some(name)));
            }
            // The name of a part without an address is not that of the page.
            if address.is_none() && observed.is_some() {
                title = None;
            }
            title = own_title.or(title);
        }
        address = observed;
        nearest = false;
        // An address that is not recorded or not known must not be replaced by
        // another one.
        if address.is_none() && !without_address {
            break;
        }
    }
    (title, address)
}

fn bounded_metadata_text(value: &str) -> bool {
    value.len() <= MAX_ACCESSIBILITY_METADATA_BYTES
        && !value
            .bytes()
            .any(|byte| byte == 0 || byte.is_ascii_control())
}

fn bounded_routing_text(value: &str) -> bool {
    !value.is_empty()
        && value.len() <= MAX_ACCESSIBILITY_ROUTING_BYTES
        && !value
            .bytes()
            .any(|byte| byte == 0 || byte.is_ascii_control())
}

fn valid_routing_pair(destination: &str, path: &str) -> bool {
    bounded_routing_text(destination) && bounded_routing_text(path)
}

fn bounded_interface_names(values: &[String]) -> bool {
    values.len() <= MAX_ACCESSIBILITY_INTERFACES
        && values.iter().all(|value| {
            !value.is_empty()
                && value.len() <= MAX_ACCESSIBILITY_INTERFACE_NAME_BYTES
                && !value
                    .bytes()
                    .any(|byte| byte == 0 || byte.is_ascii_control())
        })
}

/// zbus 5.19 exposes no per-connection inbound message-size setting (its
/// internal hard ceiling is much larger), but `call_method` returns the raw
/// body before dynamic deserialization. Check that encoded body first so a
/// peer cannot make this capture path allocate an oversized `String`.
///
/// The post-decode cap is intentionally retained: it protects this seam and
/// catches malformed/incorrectly reported wire bodies before policy sees text.
fn decode_bounded_reply<T>(
    body_len: usize,
    max_body_bytes: usize,
    deserialize: impl FnOnce() -> Result<T, ()>,
    validate: impl FnOnce(&T) -> bool,
) -> Result<T, ()> {
    if body_len > max_body_bytes {
        return Err(());
    }
    let value = deserialize()?;
    if !validate(&value) {
        return Err(());
    }
    Ok(value)
}

fn decode_bounded_text_reply(
    body_len: usize,
    deserialize: impl FnOnce() -> Result<String, ()>,
) -> Result<String, ()> {
    decode_bounded_reply(
        body_len,
        MAX_ACCESSIBILITY_TEXT_REPLY_BODY_BYTES,
        deserialize,
        |text| text.len() <= MAX_CAPTURE_BYTES,
    )
}

/// Roles belong to the object that will actually return text. A Document
/// selection may resolve to another text object, so checking only the focused
/// container would allow a password object to slip through.
fn resolved_node_is_password<P: AtspiSelectionProxy>(
    proxy: &mut P,
    node: &AccessibleNode,
    deadline: Instant,
) -> Result<bool, ()> {
    if !call_budget_remaining(deadline) {
        return Err(());
    }
    proxy
        .role(node)
        .map(|role| role == ATSPI_ROLE_PASSWORD_TEXT)
}

struct SelectedText {
    text: Zeroizing<String>,
    ranges: Vec<SelectionRange>,
}

/// Firefox and Chromium expose nested text through U+FFFC placeholders. Read
/// only the linked object's OWN selected range, never all of its text. Repeating
/// this read verifies both the expanded text and every participating range.
fn selected_text<P: AtspiSelectionProxy>(
    proxy: &mut P,
    range: &SelectionRange,
    deadline: Instant,
    path: &mut Vec<AccessibleNode>,
    remaining: &mut usize,
) -> Result<SelectedText, AccessibilitySelectionResult> {
    use AccessibilitySelectionResult::{Changed, Oversize, Secure, Unavailable};
    if !call_budget_remaining(deadline)
        || *remaining == 0
        || path.len() >= MAX_ACCESSIBILITY_DEPTH
        || path.contains(&range.node)
    {
        return Err(Unavailable);
    }
    *remaining -= 1;
    if resolved_node_is_password(proxy, &range.node, deadline).map_err(|_| Unavailable)? {
        return Err(Secure);
    }
    if !call_budget_remaining(deadline) {
        return Err(Unavailable);
    }
    let raw = Zeroizing::new(
        proxy
            .text(&range.node, range.start, range.end)
            .map_err(|_| Unavailable)?,
    );
    if raw.len() > MAX_CAPTURE_BYTES {
        return Err(Oversize);
    }
    // A malformed offset reply cannot map embedded characters to links safely.
    if raw.contains('\0') {
        return Err(AccessibilitySelectionResult::Empty);
    }
    if raw.chars().count() != (range.end - range.start) as usize {
        return Err(Unavailable);
    }
    let mut output = SelectedText {
        text: Zeroizing::new(String::new()),
        ranges: vec![range.clone()],
    };
    path.push(range.node.clone());
    for (index, character) in raw.chars().enumerate() {
        if character == '\u{fffc}' {
            if !call_budget_remaining(deadline) {
                return Err(Unavailable);
            }
            let offset = range
                .start
                .checked_add(i32::try_from(index).map_err(|_| Oversize)?)
                .ok_or(Oversize)?;
            let child = proxy
                .embedded_text_object(&range.node, offset, deadline)
                .map_err(|_| Unavailable)?;
            // A hyperlink is a routing hint, not permission to read another app
            // or arbitrary node. Its object must descend from this selected node.
            if child.destination != range.node.destination || child == range.node {
                return Err(Changed);
            }
            let mut ancestor = child.clone();
            let mut seen = Vec::new();
            loop {
                if !call_budget_remaining(deadline)
                    || seen.len() >= MAX_ACCESSIBILITY_DEPTH
                    || seen.contains(&ancestor)
                {
                    return Err(Unavailable);
                }
                seen.push(ancestor.clone());
                if resolved_node_is_password(proxy, &ancestor, deadline).map_err(|_| Unavailable)? {
                    return Err(Secure);
                }
                ancestor = proxy.parent(&ancestor).map_err(|_| Unavailable)?;
                if ancestor == range.node {
                    break;
                }
            }
            let child_range =
                text_range(proxy, &child, deadline).map_err(|result| match result {
                    AccessibilitySelectionResult::Empty => Unavailable,
                    other => other,
                })?;
            let nested = selected_text(proxy, &child_range, deadline, path, remaining)?;
            if output.text.len() + nested.text.len() > MAX_CAPTURE_BYTES {
                return Err(Oversize);
            }
            output.text.push_str(&nested.text);
            output.ranges.extend(nested.ranges);
        } else {
            if output.text.len() + character.len_utf8() > MAX_CAPTURE_BYTES {
                return Err(Oversize);
            }
            output.text.push(character);
        }
    }
    path.pop();
    Ok(output)
}

fn read_selected_text<P: AtspiSelectionProxy>(
    proxy: &mut P,
    range: &SelectionRange,
    deadline: Instant,
) -> Result<SelectedText, AccessibilitySelectionResult> {
    let mut remaining = MAX_EMBEDDED_SELECTION_OBJECTS;
    selected_text(proxy, range, deadline, &mut Vec::new(), &mut remaining)
}

fn selection_from_proxy_until<P: AtspiSelectionProxy>(
    proxy: &mut P,
    owner: Option<u32>,
    deadline: Instant,
) -> AccessibilitySelectionResult {
    let context = match find_focused_node(proxy, owner, deadline) {
        Ok(Some(node)) => node,
        // A known ambiguous, unfocused or foreign source must not import an
        // older PRIMARY offer after its claimed focus path fails validation.
        Err(FocusLookupFailure::Unverified) => return AccessibilitySelectionResult::Changed,
        Ok(None) | Err(FocusLookupFailure::Unavailable) => {
            #[cfg(feature = "native-fixture")]
            eprintln!(
                "[fixture] accessibility: no verified focus path, {} ms remaining",
                deadline
                    .saturating_duration_since(Instant::now())
                    .as_millis()
            );
            return AccessibilitySelectionResult::Unavailable;
        }
    };
    selection_from_context(proxy, context, deadline, true)
}

fn selection_from_context<P: AtspiSelectionProxy>(
    proxy: &mut P,
    context: FocusedContext,
    deadline: Instant,
    require_focus: bool,
) -> AccessibilitySelectionResult {
    let focus = context.node;
    let initial = match selection_snapshot(proxy, &focus, deadline) {
        Ok(range) => range,
        Err(result) => {
            #[cfg(feature = "native-fixture")]
            eprintln!("[fixture] accessibility: range unavailable");
            return result;
        }
    };
    let initial_is_password = match resolved_node_is_password(proxy, &initial.node, deadline) {
        Ok(password) => password,
        Err(()) => {
            #[cfg(feature = "native-fixture")]
            eprintln!("[fixture] accessibility: role unavailable");
            return AccessibilitySelectionResult::Unavailable;
        }
    };
    if initial_is_password {
        return AccessibilitySelectionResult::Secure;
    }
    let selected = match read_selected_text(proxy, &initial, deadline) {
        Ok(text) => text,
        Err(result) => return result,
    };
    if validate_capture_text(&selected.text).is_err() {
        return AccessibilitySelectionResult::Empty;
    }

    // Re-read both range and text before persistence: an app can change its
    // selection between the first AT-SPI response and the encrypted commit.
    let rechecked = match selection_snapshot(proxy, &focus, deadline) {
        Ok(range) => range,
        Err(result) => return second_look(result, deadline),
    };
    if initial != rechecked {
        return AccessibilitySelectionResult::Changed;
    }
    match resolved_node_is_password(proxy, &rechecked.node, deadline) {
        Ok(false) => {}
        Ok(true) => return AccessibilitySelectionResult::Secure,
        Err(()) => return second_look(AccessibilitySelectionResult::Unavailable, deadline),
    }
    let verified = match read_selected_text(proxy, &rechecked, deadline) {
        Ok(text) => text,
        Err(result) => return second_look(result, deadline),
    };
    if verified.text != selected.text || verified.ranges != selected.ranges {
        return AccessibilitySelectionResult::Changed;
    }

    // Source names are optional metadata. Once the bounded read is verified,
    // omit the name rather than spending the selection deadline on it.
    let application = call_budget_remaining(deadline)
        .then(|| proxy.exposed_name(&context.application).ok().flatten())
        .flatten()
        .and_then(|value| optional_exposed_name(Some(value)));
    let window = call_budget_remaining(deadline)
        .then(|| proxy.exposed_name(&context.window).ok().flatten())
        .flatten()
        .and_then(|value| optional_exposed_name(Some(value)));
    let (document_title, document_uri) = document_of(
        proxy,
        std::iter::once(&focus).chain(context.ancestors.iter().rev()),
        // The check below still needs its time, and a source is optional.
        deadline - ACCESSIBILITY_TOTAL_BUDGET / 4,
    );
    // Metadata and expanded text belong to the same focus path. A user switch
    // during this one-shot read invalidates the observation instead of pairing
    // old text with a new foreground app.
    let still_there = if require_focus {
        validate_foreground(proxy, &focus, &context.window, deadline)
    } else {
        // A toolbar click can move focus. The recently observed source must
        // still have the same node/window/application ancestry. Its text will
        // also be compared with the explicit PRIMARY offer by the caller.
        validate_anchor(
            proxy,
            &focus,
            &context.window,
            &context.application,
            deadline,
        )
    };
    if let Err(failure) = still_there {
        return failure.into();
    }
    AccessibilitySelectionResult::Exact(VerifiedAccessibilitySelection {
        // Keep the only final selected-text copy zeroizing through persistence;
        // `commands` also clears it directly after the spool transaction.
        text: selected.text,
        application,
        window,
        document_title,
        document_uri,
    })
}

/// What a second reading that did not succeed says about the first one: the
/// selection is not what it was, unless there was no time left to ask.
fn second_look(
    result: AccessibilitySelectionResult,
    deadline: Instant,
) -> AccessibilitySelectionResult {
    match result {
        AccessibilitySelectionResult::Secure => result,
        AccessibilitySelectionResult::Unavailable if !call_budget_remaining(deadline) => result,
        _ => AccessibilitySelectionResult::Changed,
    }
}

fn selection_from_connected_proxy<P: AtspiSelectionProxy>(
    owner: Option<u32>,
    deadline: Instant,
    connect: impl FnOnce(Instant) -> Result<P, ()>,
) -> AccessibilitySelectionResult {
    let Ok(mut proxy) = connect(deadline) else {
        #[cfg(feature = "native-fixture")]
        eprintln!("[fixture] accessibility: connection unavailable");
        return AccessibilitySelectionResult::Unavailable;
    };
    selection_from_proxy_until(&mut proxy, owner, deadline)
}

#[cfg(test)]
fn selection_from_proxy<P: AtspiSelectionProxy>(proxy: &mut P) -> AccessibilitySelectionResult {
    selection_from_proxy_until(proxy, None, Instant::now() + ACCESSIBILITY_TOTAL_BUDGET)
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
struct ZbusAtspiProxy {
    connection: zbus::blocking::Connection,
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
impl ZbusAtspiProxy {
    fn new(deadline: Instant) -> Result<Self, ()> {
        let session = establish_connection_within_deadline(deadline, async {
            zbus::connection::Builder::session()
                .map_err(|_| ())?
                .method_timeout(ACCESSIBILITY_CALL_TIMEOUT)
                .build()
                .await
                .map_err(|_| ())
        })?;
        let session = zbus::blocking::Connection::from(session);
        if !call_budget_remaining(deadline) {
            return Err(());
        }
        let bus =
            zbus::blocking::Proxy::new(&session, A11Y_BUS_NAME, A11Y_BUS_PATH, A11Y_BUS_INTERFACE)
                .map_err(|_| ())?;
        let reply = bus.call_method("GetAddress", &()).map_err(|_| ())?;
        let body = reply.body();
        let address: String = decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_ROUTING_BYTES + 8,
            || body.deserialize::<String>().map_err(|_| ()),
            |address| bounded_routing_text(address),
        )?;
        let connection = establish_connection_within_deadline(deadline, async {
            zbus::connection::Builder::address(address.as_str())
                .map_err(|_| ())?
                .method_timeout(ACCESSIBILITY_CALL_TIMEOUT)
                .build()
                .await
                .map_err(|_| ())
        })?;
        let connection = zbus::blocking::Connection::from(connection);
        Ok(Self { connection })
    }

    fn accessible_proxy(
        &self,
        node: &AccessibleNode,
    ) -> Result<zbus::blocking::Proxy<'static>, ()> {
        zbus::blocking::Proxy::new_owned(
            self.connection.clone(),
            node.destination.clone(),
            node.path.clone(),
            ACCESSIBLE_INTERFACE,
        )
        .map_err(|_| ())
    }

    fn interface_proxy(
        &self,
        node: &AccessibleNode,
        interface: &str,
    ) -> Result<zbus::blocking::Proxy<'static>, ()> {
        zbus::blocking::Proxy::new_owned(
            self.connection.clone(),
            node.destination.clone(),
            node.path.clone(),
            interface.to_owned(),
        )
        .map_err(|_| ())
    }
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn hyperlink_integer(value: &zbus::zvariant::OwnedValue, anchors: bool) -> Result<i32, ()> {
    // The published XML uses int16 for NAnchors, while Firefox's ATK bridge
    // returns int32. Both remain bounded signed integers; other types fail.
    i32::try_from(value)
        .or_else(|error| {
            if anchors {
                i16::try_from(value).map(i32::from)
            } else {
                Err(error)
            }
        })
        .map_err(|_| ())
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
impl AtspiSelectionProxy for ZbusAtspiProxy {
    fn focused_text_candidates(
        &mut self,
        window: &AccessibleNode,
        deadline: Instant,
    ) -> Result<Option<Vec<AccessibleNode>>, ()> {
        use zbus::zvariant::OwnedObjectPath;
        if !call_budget_remaining(deadline) {
            return Err(());
        }
        if !self
            .interfaces(window)?
            .iter()
            .any(|value| value == COLLECTION_INTERFACE)
        {
            return Ok(None);
        }
        if !call_budget_remaining(deadline) {
            return Err(());
        }
        // Match ALL focused states and the Text interface; canonical order,
        // at most two hits. The server avoids hundreds of hidden toolbar/font
        // children in LibreOffice, keeping the existing 300 ms gesture budget.
        let rule = (
            vec![1_i32 << ATSPI_STATE_FOCUSED, 0],
            1_i32,
            std::collections::HashMap::<String, String>::new(),
            1_i32,
            Vec::<i32>::new(),
            1_i32,
            vec!["Text"],
            1_i32,
            false,
        );
        let reply = self
            .interface_proxy(window, COLLECTION_INTERFACE)?
            .call_method("GetMatches", &(rule, 1_u32, 2_i32, true))
            .map_err(|_| ())?;
        let body = reply.body();
        let matches: Vec<(String, OwnedObjectPath)> = decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES * 2 + 16,
            || body.deserialize().map_err(|_| ()),
            |values: &Vec<(String, OwnedObjectPath)>| {
                values.len() <= 2
                    && values
                        .iter()
                        .all(|(destination, path)| valid_routing_pair(destination, path.as_str()))
            },
        )?;
        Ok(Some(
            matches
                .into_iter()
                .map(|(destination, path)| AccessibleNode {
                    destination,
                    path: path.as_str().to_owned(),
                })
                .collect(),
        ))
    }

    fn parent(&mut self, node: &AccessibleNode) -> Result<AccessibleNode, ()> {
        use zbus::zvariant::{OwnedObjectPath, OwnedValue};
        let reply = self
            .interface_proxy(node, DBUS_PROPERTIES_INTERFACE)?
            .call_method("Get", &(ACCESSIBLE_INTERFACE, "Parent"))
            .map_err(|_| ())?;
        let body = reply.body();
        let (destination, path): (String, OwnedObjectPath) = decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES + 16,
            || {
                let value = body.deserialize::<OwnedValue>().map_err(|_| ())?;
                <(String, OwnedObjectPath)>::try_from(value).map_err(|_| ())
            },
            |(destination, path)| valid_routing_pair(destination, path.as_str()),
        )?;
        Ok(AccessibleNode {
            destination,
            path: path.as_str().to_owned(),
        })
    }

    fn embedded_text_object(
        &mut self,
        node: &AccessibleNode,
        offset: i32,
        deadline: Instant,
    ) -> Result<AccessibleNode, ()> {
        use zbus::zvariant::{OwnedObjectPath, OwnedValue};
        if !call_budget_remaining(deadline)
            || !self
                .interfaces(node)?
                .iter()
                .any(|i| i == HYPERTEXT_INTERFACE)
        {
            return Err(());
        }
        if !call_budget_remaining(deadline) {
            return Err(());
        }
        let proxy = self.interface_proxy(node, HYPERTEXT_INTERFACE)?;
        let index: i32 = proxy.call("GetLinkIndex", &offset).map_err(|_| ())?;
        if index < 0 || !call_budget_remaining(deadline) {
            return Err(());
        }
        let reply = proxy.call_method("GetLink", &index).map_err(|_| ())?;
        let body = reply.body();
        let (destination, path): (String, OwnedObjectPath) = decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES,
            || body.deserialize().map_err(|_| ()),
            |(d, p): &(String, OwnedObjectPath)| valid_routing_pair(d, p.as_str()),
        )?;
        if destination != node.destination {
            return Err(());
        }
        let link = AccessibleNode {
            destination,
            path: path.as_str().to_owned(),
        };
        let mut values = Vec::new();
        for property in ["NAnchors", "StartIndex", "EndIndex"] {
            if !call_budget_remaining(deadline) {
                return Err(());
            }
            let reply = self
                .interface_proxy(&link, DBUS_PROPERTIES_INTERFACE)?
                .call_method("Get", &(HYPERLINK_INTERFACE, property))
                .map_err(|_| ())?;
            let body = reply.body();
            let value: OwnedValue = decode_bounded_reply(
                body.len(),
                32,
                || body.deserialize().map_err(|_| ()),
                |_| true,
            )?;
            let integer = hyperlink_integer(&value, property == "NAnchors")?;
            values.push(integer);
        }
        if values != [1, offset, offset.checked_add(1).ok_or(())?]
            || !call_budget_remaining(deadline)
        {
            return Err(());
        }
        let reply = self
            .interface_proxy(&link, HYPERLINK_INTERFACE)?
            .call_method("GetObject", &0_i32)
            .map_err(|_| ())?;
        let body = reply.body();
        let (destination, path): (String, OwnedObjectPath) = decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES,
            || body.deserialize().map_err(|_| ()),
            |(d, p): &(String, OwnedObjectPath)| valid_routing_pair(d, p.as_str()),
        )?;
        Ok(AccessibleNode {
            destination,
            path: path.as_str().to_owned(),
        })
    }

    fn desktop_roots(&mut self) -> Result<Vec<AccessibleNode>, ()> {
        Ok(vec![AccessibleNode {
            destination: REGISTRY_NAME.to_owned(),
            path: REGISTRY_ACCESSIBLE_ROOT_PATH.to_owned(),
        }])
    }

    fn state_words(&mut self, node: &AccessibleNode) -> Result<Vec<u32>, ()> {
        let reply = self
            .accessible_proxy(node)?
            .call_method("GetState", &())
            .map_err(|_| ())?;
        let body = reply.body();
        decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_STATE_REPLY_BODY_BYTES,
            || body.deserialize::<Vec<u32>>().map_err(|_| ()),
            |words: &Vec<u32>| words.len() <= MAX_ACCESSIBILITY_STATE_WORDS,
        )
    }

    fn child_count(&mut self, node: &AccessibleNode) -> Result<i32, ()> {
        use zbus::zvariant::OwnedValue;

        let properties = self.interface_proxy(node, DBUS_PROPERTIES_INTERFACE)?;
        let reply = properties
            .call_method("Get", &(ACCESSIBLE_INTERFACE, "ChildCount"))
            .map_err(|_| ())?;
        let body = reply.body();
        decode_bounded_reply(
            body.len(),
            32,
            || {
                let value = body.deserialize::<OwnedValue>().map_err(|_| ())?;
                i32::try_from(value).map_err(|_| ())
            },
            |_| true,
        )
    }

    fn process_id(&mut self, application: &AccessibleNode) -> Result<u32, ()> {
        let bus = zbus::blocking::Proxy::new(
            &self.connection,
            "org.freedesktop.DBus",
            "/org/freedesktop/DBus",
            "org.freedesktop.DBus",
        )
        .map_err(|_| ())?;
        let reply = bus
            .call_method(
                "GetConnectionUnixProcessID",
                &(application.destination.as_str(),),
            )
            .map_err(|_| ())?;
        let body = reply.body();
        decode_bounded_reply(
            body.len(),
            16,
            || body.deserialize::<u32>().map_err(|_| ()),
            |_| true,
        )
    }

    fn child_at(&mut self, node: &AccessibleNode, index: i32) -> Result<AccessibleNode, ()> {
        use zbus::zvariant::OwnedObjectPath;

        let reply = self
            .accessible_proxy(node)?
            .call_method("GetChildAtIndex", &index)
            .map_err(|_| ())?;
        let body = reply.body();
        let (destination, path): (String, OwnedObjectPath) = decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES,
            || {
                body.deserialize::<(String, OwnedObjectPath)>()
                    .map_err(|_| ())
            },
            |(destination, path)| valid_routing_pair(destination, path.as_str()),
        )?;
        Ok(AccessibleNode {
            destination,
            path: path.as_str().to_owned(),
        })
    }

    fn role(&mut self, node: &AccessibleNode) -> Result<u32, ()> {
        self.accessible_proxy(node)?
            .call("GetRole", &())
            .map_err(|_| ())
    }

    fn interfaces(&mut self, node: &AccessibleNode) -> Result<Vec<String>, ()> {
        let reply = self
            .accessible_proxy(node)?
            .call_method("GetInterfaces", &())
            .map_err(|_| ())?;
        let body = reply.body();
        decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_INTERFACES_REPLY_BODY_BYTES,
            || body.deserialize::<Vec<String>>().map_err(|_| ()),
            |interfaces: &Vec<String>| bounded_interface_names(interfaces),
        )
    }

    fn text_selection_count(&mut self, node: &AccessibleNode) -> Result<i32, ()> {
        self.interface_proxy(node, TEXT_INTERFACE)?
            .call("GetNSelections", &())
            .map_err(|_| ())
    }

    fn text_selection(&mut self, node: &AccessibleNode, index: i32) -> Result<(i32, i32), ()> {
        self.interface_proxy(node, TEXT_INTERFACE)?
            .call("GetSelection", &index)
            .map_err(|_| ())
    }

    fn text(&mut self, node: &AccessibleNode, start: i32, end: i32) -> Result<String, ()> {
        let reply = self
            .interface_proxy(node, TEXT_INTERFACE)?
            .call_method("GetText", &(start, end))
            .map_err(|_| ())?;
        let body = reply.body();
        decode_bounded_text_reply(body.len(), || body.deserialize::<String>().map_err(|_| ()))
    }

    fn document_selections(
        &mut self,
        node: &AccessibleNode,
    ) -> Result<Option<Vec<DocumentSelection>>, ()> {
        use zbus::zvariant::OwnedObjectPath;

        type ObjectRef = (String, OwnedObjectPath);
        type WireSelection = (ObjectRef, i32, ObjectRef, i32, bool);
        let reply = match self
            .interface_proxy(node, DOCUMENT_INTERFACE)?
            .call_method("GetTextSelections", &())
        {
            Ok(reply) => reply,
            // Document.GetTextSelections is optional (AT-SPI 2.52+). Falling
            // back to Text is intentional, but no error text crosses the UI.
            Err(_) => return Ok(None),
        };
        let body = reply.body();
        let wire: Vec<WireSelection> = match decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_DOCUMENT_REPLY_BODY_BYTES,
            || body.deserialize::<Vec<WireSelection>>().map_err(|_| ()),
            |selections: &Vec<WireSelection>| {
                selections.len() <= MAX_ACCESSIBILITY_DOCUMENT_SELECTIONS
                    && selections.iter().all(
                        |(
                            (start_destination, start_path),
                            _,
                            (end_destination, end_path),
                            _,
                            _,
                        )| {
                            valid_routing_pair(start_destination, start_path.as_str())
                                && valid_routing_pair(end_destination, end_path.as_str())
                        },
                    )
            },
        ) {
            Ok(value) => value,
            Err(_) => return Ok(None),
        };
        Ok(Some(
            wire.into_iter()
                .map(
                    |(
                        (start_destination, start_path),
                        start,
                        (end_destination, end_path),
                        end,
                        _,
                    )| {
                        DocumentSelection {
                            start_node: AccessibleNode {
                                destination: start_destination,
                                path: start_path.as_str().to_owned(),
                            },
                            start,
                            end_node: AccessibleNode {
                                destination: end_destination,
                                path: end_path.as_str().to_owned(),
                            },
                            end,
                        }
                    },
                )
                .collect(),
        ))
    }

    fn exposed_name(&mut self, node: &AccessibleNode) -> Result<Option<String>, ()> {
        use zbus::zvariant::OwnedValue;
        let properties = self.interface_proxy(node, DBUS_PROPERTIES_INTERFACE)?;
        let reply = properties
            .call_method("Get", &(ACCESSIBLE_INTERFACE, "Name"))
            .map_err(|_| ())?;
        let body = reply.body();
        decode_bounded_reply(
            body.len(),
            MAX_ACCESSIBILITY_METADATA_REPLY_BODY_BYTES + 16,
            || {
                let value = body.deserialize::<OwnedValue>().map_err(|_| ())?;
                String::try_from(value).map_err(|_| ())
            },
            |name: &String| bounded_metadata_text(name),
        )
        .map(Some)
    }

    fn document_attributes(&mut self, node: &AccessibleNode) -> Result<Vec<(String, String)>, ()> {
        let proxy = self.interface_proxy(node, DOCUMENT_INTERFACE)?;
        let reply = proxy.call_method("GetAttributes", &()).map_err(|_| ())?;
        let body = reply.body();
        let attributes: std::collections::HashMap<String, String> = decode_bounded_reply(
            body.len(),
            16 * 1024,
            || body.deserialize().map_err(|_| ()),
            |attributes: &std::collections::HashMap<String, String>| {
                attributes.len() <= 32
                    && attributes
                        .iter()
                        .all(|(key, value)| key.len() <= 128 && bounded_metadata_text(value))
            },
        )?;
        Ok(attributes.into_iter().collect())
    }
}

/// Document metadata for an explicitly observed foreground window. This does
/// not read Text/Document selections, text contents or clipboard offers.
#[derive(Default)]
pub(crate) struct ObservedDocumentContext {
    pub application: Option<String>,
    pub window: Option<String>,
    pub title: Option<String>,
    pub uri: Option<String>,
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
pub(crate) fn read_document_context_once(
    pid: u32,
    caption: Option<&str>,
) -> Option<ObservedDocumentContext> {
    use zbus::zvariant::OwnedObjectPath;
    let deadline = Instant::now() + ACCESSIBILITY_TOTAL_BUDGET;
    let mut proxy = ZbusAtspiProxy::new(deadline).ok()?;
    let desktop = proxy.desktop_roots().ok()?.into_iter().next()?;
    let count = proxy.child_count(&desktop).ok()?;
    let mut chosen = None;
    for index in (count.saturating_sub(MAX_ACCESSIBILITY_APPLICATIONS as i32)..count).rev() {
        if !call_budget_remaining(deadline) {
            break;
        }
        let Ok(application) = proxy.child_at(&desktop, index) else {
            continue;
        };
        if !call_budget_remaining(deadline) {
            break;
        }
        if proxy.process_id(&application) != Ok(pid) {
            continue;
        }
        let windows = proxy.child_count(&application).ok()?;
        for index in
            (windows.saturating_sub(MAX_ACCESSIBILITY_CHILDREN_PER_NODE as i32)..windows).rev()
        {
            if !call_budget_remaining(deadline) {
                break;
            }
            let window = proxy.child_at(&application, index).ok()?;
            let name = proxy.exposed_name(&window).ok().flatten();
            let matches = if let Some(caption) = caption {
                name.as_deref() == Some(caption)
            } else {
                state_is_active(&proxy.state_words(&window).ok()?)
            };
            if matches {
                // Ambiguous windows must never lend their URL to another one.
                if chosen.is_some() {
                    return None;
                }
                chosen = Some((application.clone(), window, name));
            }
        }
    }
    let (application, window, name) = chosen?;
    let mut result = ObservedDocumentContext {
        application: call_budget_remaining(deadline)
            .then(|| proxy.exposed_name(&application).ok().flatten())
            .flatten(),
        window: name,
        ..Default::default()
    };
    if !call_budget_remaining(deadline) {
        return Some(result);
    }
    // Only SHOWING Document objects in this exact window; two hits expose an
    // iframe/multi-document ambiguity. No arbitrary application tree scan.
    let rule = (
        vec![1_i32 << 25, 0],
        1_i32,
        std::collections::HashMap::<String, String>::new(),
        1_i32,
        Vec::<i32>::new(),
        1_i32,
        vec!["Document"],
        1_i32,
        false,
    );
    let reply = proxy
        .interface_proxy(&window, COLLECTION_INTERFACE)
        .ok()?
        .call_method("GetMatches", &(rule, 1_u32, 2_i32, true))
        .ok()?;
    let body = reply.body();
    let documents: Vec<(String, OwnedObjectPath)> = decode_bounded_reply(
        body.len(),
        MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES * 2 + 16,
        || body.deserialize().map_err(|_| ()),
        |values: &Vec<(String, OwnedObjectPath)>| {
            values.len() <= 2
                && values
                    .iter()
                    .all(|(d, p)| valid_routing_pair(d, p.as_str()))
        },
    )
    .ok()?;
    if documents.len() != 1 {
        return Some(result);
    }
    let (destination, path) = documents.into_iter().next()?;
    if destination != window.destination {
        return Some(result);
    }
    let document = AccessibleNode {
        destination,
        path: path.as_str().to_owned(),
    };
    // Verify ancestry even if a Collection implementation returns a bad match.
    let mut node = document.clone();
    let mut in_window = false;
    for _ in 0..MAX_ACCESSIBILITY_DEPTH {
        if node == window {
            in_window = true;
            break;
        }
        if !call_budget_remaining(deadline) {
            break;
        }
        let Ok(parent) = proxy.parent(&node) else {
            break;
        };
        if parent.destination != window.destination {
            break;
        }
        node = parent;
    }
    if !in_window || !call_budget_remaining(deadline) {
        return Some(result);
    }
    if let Ok(attributes) = proxy.document_attributes(&document) {
        for (key, value) in attributes {
            match key.to_ascii_lowercase().as_str() {
                "title" | "doc-title" => result.title = optional_exposed_name(Some(value)),
                "uri" | "url" | "docurl" | "doc-url" => result.uri = observed_document_uri(&value),
                _ => {}
            }
        }
    }
    if result.title.is_none() && call_budget_remaining(deadline) {
        result.title = proxy
            .exposed_name(&document)
            .ok()
            .flatten()
            .and_then(|name| optional_exposed_name(Some(name)));
    }
    Some(result)
}

/// Query the current accessible tree exactly once for one explicit capture
/// gesture. The function is Linux- and feature-gated by its only caller.
/// Transient AT-SPI routing only: no names, URLs, selection ranges or text.
pub(crate) struct SelectionAnchor {
    context: FocusedContext,
    observed_at: Instant,
}

impl SelectionAnchor {
    pub(crate) fn is_fresh(&self) -> bool {
        self.observed_at.elapsed() < Duration::from_secs(3)
    }
}

/// Pointer entry primes only an identity, in the application whose window is in
/// front. No selected text or metadata is queried.
pub(crate) fn observe_focus_anchor_once(owner: Option<u32>) -> Option<SelectionAnchor> {
    let observed_at = Instant::now();
    let deadline = observed_at + ACCESSIBILITY_TOTAL_BUDGET;
    let mut proxy = ZbusAtspiProxy::new(deadline).ok()?;
    let context = find_focused_node(&mut proxy, owner, deadline).ok()??;
    Some(SelectionAnchor {
        context,
        observed_at,
    })
}

pub(crate) fn read_anchored_selection_once(
    anchor: SelectionAnchor,
) -> AccessibilitySelectionResult {
    if !anchor.is_fresh() {
        return AccessibilitySelectionResult::Unavailable;
    }
    let deadline = Instant::now() + ACCESSIBILITY_TOTAL_BUDGET;
    let Ok(mut proxy) = ZbusAtspiProxy::new(deadline) else {
        return AccessibilitySelectionResult::Unavailable;
    };
    if let Err(failure) = validate_anchor(
        &mut proxy,
        &anchor.context.node,
        &anchor.context.window,
        &anchor.context.application,
        deadline,
    ) {
        return failure.into();
    }
    selection_from_context(&mut proxy, anchor.context, deadline, false)
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
pub(crate) fn read_focused_selection_once(owner: Option<u32>) -> AccessibilitySelectionResult {
    let deadline = Instant::now() + ACCESSIBILITY_TOTAL_BUDGET;
    selection_from_connected_proxy(owner, deadline, ZbusAtspiProxy::new)
}

#[cfg(test)]
mod tests {
    use std::collections::{HashMap, VecDeque};

    use super::*;

    #[derive(Clone)]
    struct FakeNode {
        active: bool,
        focused: bool,
        role: u32,
        interfaces: Vec<String>,
        children: Vec<AccessibleNode>,
        selections: VecDeque<Result<(i32, i32), ()>>,
        text: VecDeque<Result<String, ()>>,
        document: Option<Vec<DocumentSelection>>,
    }

    struct FakeProxy {
        roots: Vec<AccessibleNode>,
        nodes: HashMap<String, FakeNode>,
        application: Result<Option<String>, ()>,
        window: Option<String>,
        attributes: Vec<(String, String)>,
        /// Name and address of single nodes; the others share `attributes`.
        documents: HashMap<String, (&'static str, &'static str)>,
        method_calls: Vec<&'static str>,
        focused_matches: Option<Vec<AccessibleNode>>,
        embedded: HashMap<(String, i32), AccessibleNode>,
        processes: HashMap<String, u32>,
    }

    impl FakeProxy {
        fn one_text(selection_steps: &[(i32, i32)], text_steps: &[&str]) -> Self {
            let root = AccessibleNode::test("root");
            let application = AccessibleNode::test("application");
            let window = AccessibleNode::test("window");
            let focus = AccessibleNode::test("focus");
            let mut nodes = HashMap::new();
            nodes.insert(
                root.path.clone(),
                FakeNode {
                    active: false,
                    focused: false,
                    role: 0,
                    interfaces: vec![],
                    children: vec![application.clone()],
                    selections: VecDeque::new(),
                    text: VecDeque::new(),
                    document: None,
                },
            );
            nodes.insert(
                application.path.clone(),
                FakeNode {
                    active: false,
                    focused: false,
                    role: 0,
                    interfaces: vec![],
                    children: vec![window.clone()],
                    selections: VecDeque::new(),
                    text: VecDeque::new(),
                    document: None,
                },
            );
            nodes.insert(
                window.path.clone(),
                FakeNode {
                    active: true,
                    focused: false,
                    role: 0,
                    interfaces: vec![],
                    children: vec![focus.clone()],
                    selections: VecDeque::new(),
                    text: VecDeque::new(),
                    document: None,
                },
            );
            nodes.insert(
                focus.path.clone(),
                FakeNode {
                    active: false,
                    focused: true,
                    role: 0,
                    interfaces: vec![TEXT_INTERFACE.to_owned()],
                    children: vec![],
                    selections: selection_steps.iter().copied().map(Ok).collect(),
                    text: text_steps
                        .iter()
                        .map(|text| Ok((*text).to_owned()))
                        .collect(),
                    document: None,
                },
            );
            Self {
                roots: vec![root],
                nodes,
                application: Ok(Some("Reader".to_owned())),
                window: None,
                attributes: Vec::new(),
                documents: HashMap::new(),
                method_calls: Vec::new(),
                focused_matches: None,
                embedded: HashMap::new(),
                processes: HashMap::new(),
            }
        }

        fn node(&self, node: &AccessibleNode) -> Result<&FakeNode, ()> {
            self.nodes.get(&node.path).ok_or(())
        }

        fn node_mut(&mut self, node: &AccessibleNode) -> Result<&mut FakeNode, ()> {
            self.nodes.get_mut(&node.path).ok_or(())
        }
    }

    impl AtspiSelectionProxy for FakeProxy {
        fn process_id(&mut self, application: &AccessibleNode) -> Result<u32, ()> {
            self.method_calls.push("GetConnectionUnixProcessID");
            self.processes.get(&application.path).copied().ok_or(())
        }
        fn embedded_text_object(
            &mut self,
            node: &AccessibleNode,
            offset: i32,
            _deadline: Instant,
        ) -> Result<AccessibleNode, ()> {
            self.method_calls.push("GetEmbeddedObject");
            self.embedded
                .get(&(node.path.clone(), offset))
                .cloned()
                .ok_or(())
        }
        fn focused_text_candidates(
            &mut self,
            _window: &AccessibleNode,
            _deadline: Instant,
        ) -> Result<Option<Vec<AccessibleNode>>, ()> {
            self.method_calls.push("GetMatches");
            Ok(self.focused_matches.clone())
        }
        fn parent(&mut self, node: &AccessibleNode) -> Result<AccessibleNode, ()> {
            self.method_calls.push("GetParent");
            self.nodes
                .iter()
                .find(|(_, value)| value.children.contains(node))
                .map(|(path, _)| AccessibleNode {
                    destination: node.destination.clone(),
                    path: path.clone(),
                })
                .ok_or(())
        }
        fn desktop_roots(&mut self) -> Result<Vec<AccessibleNode>, ()> {
            self.method_calls.push("GetDesktop");
            Ok(self.roots.clone())
        }
        fn state_words(&mut self, node: &AccessibleNode) -> Result<Vec<u32>, ()> {
            self.method_calls.push("GetState");
            let mut states = vec![0; 1];
            if self.node(node)?.active {
                states[0] |= 1 << ATSPI_STATE_ACTIVE;
            }
            if self.node(node)?.focused {
                states[0] |= 1 << ATSPI_STATE_FOCUSED;
            }
            Ok(states)
        }
        fn child_count(&mut self, node: &AccessibleNode) -> Result<i32, ()> {
            self.method_calls.push("GetChildCount");
            i32::try_from(self.node(node)?.children.len()).map_err(|_| ())
        }
        fn child_at(&mut self, node: &AccessibleNode, index: i32) -> Result<AccessibleNode, ()> {
            self.method_calls.push("GetChildAtIndex");
            self.node(node)?
                .children
                .get(usize::try_from(index).map_err(|_| ())?)
                .cloned()
                .ok_or(())
        }
        fn role(&mut self, node: &AccessibleNode) -> Result<u32, ()> {
            self.method_calls.push("GetRole");
            Ok(self.node(node)?.role)
        }
        fn interfaces(&mut self, node: &AccessibleNode) -> Result<Vec<String>, ()> {
            self.method_calls.push("GetInterfaces");
            Ok(self.node(node)?.interfaces.clone())
        }
        fn text_selection_count(&mut self, node: &AccessibleNode) -> Result<i32, ()> {
            self.method_calls.push("GetNSelections");
            let len = self.node(node)?.selections.len();
            if len == 0 { Ok(0) } else { Ok(1) }
        }
        fn text_selection(&mut self, node: &AccessibleNode, _index: i32) -> Result<(i32, i32), ()> {
            self.method_calls.push("GetSelection");
            self.node_mut(node)?.selections.pop_front().ok_or(())?
        }
        fn text(&mut self, node: &AccessibleNode, _start: i32, _end: i32) -> Result<String, ()> {
            self.method_calls.push("GetText");
            self.node_mut(node)?.text.pop_front().ok_or(())?
        }
        fn document_selections(
            &mut self,
            node: &AccessibleNode,
        ) -> Result<Option<Vec<DocumentSelection>>, ()> {
            self.method_calls.push("GetTextSelections");
            Ok(self.node(node)?.document.clone())
        }
        fn exposed_name(&mut self, node: &AccessibleNode) -> Result<Option<String>, ()> {
            self.method_calls.push("Get");
            if let Some((name, _)) = self.documents.get(&node.path) {
                Ok(Some((*name).to_owned()))
            } else if node.path.ends_with("/application") {
                self.application.clone()
            } else {
                Ok(self.window.clone())
            }
        }
        fn document_attributes(
            &mut self,
            node: &AccessibleNode,
        ) -> Result<Vec<(String, String)>, ()> {
            self.method_calls.push("GetAttributes");
            if let Some((_, address)) = self.documents.get(&node.path) {
                if *address == UNANSWERED {
                    return Err(());
                }
                return Ok(vec![
                    ("Title".to_owned(), String::new()),
                    ("URI".to_owned(), (*address).to_owned()),
                ]);
            }
            Ok(self.attributes.clone())
        }
    }

    fn nested_selection() -> FakeProxy {
        let mut proxy = FakeProxy::one_text(&[(0, 1), (0, 1)], &["\u{fffc}", "\u{fffc}"]);
        let focus = AccessibleNode::test("focus");
        let paragraph = AccessibleNode::test("paragraph");
        let inline = AccessibleNode::test("inline");
        proxy.nodes.get_mut(&focus.path).unwrap().children = vec![paragraph.clone()];
        proxy
            .nodes
            .get_mut(&focus.path)
            .unwrap()
            .interfaces
            .push(DOCUMENT_INTERFACE.to_owned());
        let base = proxy.nodes.get(&focus.path).unwrap().clone();
        let mut child = base.clone();
        child.focused = false;
        child.interfaces = vec![TEXT_INTERFACE.to_owned()];
        child.children = vec![inline.clone()];
        child.selections = [(0, 9), (0, 9)].into_iter().map(Ok).collect();
        child.text = ["Before \u{fffc}!", "Before \u{fffc}!"]
            .into_iter()
            .map(|s| Ok(s.to_owned()))
            .collect();
        proxy.nodes.insert(paragraph.path.clone(), child);
        let mut leaf = base;
        leaf.focused = false;
        leaf.interfaces = vec![TEXT_INTERFACE.to_owned()];
        leaf.children = vec![];
        leaf.selections = [(0, 7), (0, 7)].into_iter().map(Ok).collect();
        leaf.text = ["Café 世界", "Café 世界"]
            .into_iter()
            .map(|s| Ok(s.to_owned()))
            .collect();
        proxy.nodes.insert(inline.path.clone(), leaf);
        proxy.embedded.insert((focus.path, 0), paragraph.clone());
        proxy.embedded.insert((paragraph.path, 7), inline);
        proxy.attributes = vec![(
            "DocURL".to_owned(),
            "https://example.test/article".to_owned(),
        )];
        proxy
    }

    #[test]
    fn pointer_identity_discovery_never_reads_text_ranges_names_or_document_metadata() {
        let mut proxy = nested_selection();
        assert!(
            find_focused_node(
                &mut proxy,
                None,
                Instant::now() + ACCESSIBILITY_TOTAL_BUDGET
            )
            .unwrap()
            .is_some()
        );
        for forbidden in [
            "Get",
            "GetText",
            "GetSelection",
            "GetNSelections",
            "GetTextSelections",
            "GetAttributes",
        ] {
            assert!(!proxy.method_calls.contains(&forbidden));
        }
    }

    #[test]
    fn a_recent_source_can_be_revalidated_after_toolbar_focus_without_guessing_a_new_app() {
        let mut proxy = nested_selection();
        let context = find_focused_node(
            &mut proxy,
            None,
            Instant::now() + ACCESSIBILITY_TOTAL_BUDGET,
        )
        .unwrap()
        .unwrap();
        proxy.nodes.get_mut(&context.window.path).unwrap().active = false;
        proxy.nodes.get_mut(&context.node.path).unwrap().focused = false;
        assert!(matches!(
            selection_from_context(
                &mut proxy,
                context,
                Instant::now() + ACCESSIBILITY_TOTAL_BUDGET,
                false
            ),
            AccessibilitySelectionResult::Exact(_)
        ));
        let mut normal = nested_selection();
        normal
            .nodes
            .get_mut(&AccessibleNode::test("window").path)
            .unwrap()
            .active = false;
        assert_eq!(
            selection_from_proxy(&mut normal),
            AccessibilitySelectionResult::Unavailable
        );
    }

    #[test]
    fn anchor_count_accepts_both_documented_and_firefox_bridge_wire_types() {
        assert_eq!(hyperlink_integer(&1_i16.into(), true), Ok(1));
        assert_eq!(hyperlink_integer(&1_i32.into(), true), Ok(1));
        assert!(hyperlink_integer(&1_i16.into(), false).is_err());
        assert!(hyperlink_integer(&1_u32.into(), true).is_err());
    }

    #[test]
    fn ordinary_document_selection_resolves_nested_objects_with_source_metadata() {
        let AccessibilitySelectionResult::Exact(selected) =
            selection_from_proxy(&mut nested_selection())
        else {
            panic!("nested selected text");
        };
        assert_eq!(&*selected.text, "Before Café 世界!");
        assert_eq!(
            selected.document_uri.as_deref(),
            Some("https://example.test/article")
        );
    }

    #[test]
    fn unresolved_embedded_placeholder_is_unavailable_instead_of_a_glyph_capture() {
        let mut proxy = FakeProxy::one_text(&[(0, 1), (0, 1)], &["\u{fffc}", "\u{fffc}"]);
        assert_eq!(
            selection_from_proxy(&mut proxy),
            AccessibilitySelectionResult::Unavailable
        );
    }

    #[test]
    fn embedded_selection_change_or_password_cannot_be_relabelled_as_verified_text() {
        let mut changed = nested_selection();
        changed
            .nodes
            .get_mut(&AccessibleNode::test("inline").path)
            .unwrap()
            .selections[1] = Ok((1, 7));
        assert_eq!(
            selection_from_proxy(&mut changed),
            AccessibilitySelectionResult::Changed
        );
        let mut secure = nested_selection();
        secure
            .nodes
            .get_mut(&AccessibleNode::test("inline").path)
            .unwrap()
            .role = ATSPI_ROLE_PASSWORD_TEXT;
        assert_eq!(
            selection_from_proxy(&mut secure),
            AccessibilitySelectionResult::Secure
        );
    }

    #[test]
    fn foreign_or_unrelated_embedded_object_is_not_read() {
        let mut proxy = nested_selection();
        let foreign = AccessibleNode {
            destination: "org.other.App".to_owned(),
            path: AccessibleNode::test("paragraph").path,
        };
        proxy
            .embedded
            .insert((AccessibleNode::test("focus").path, 0), foreign);
        assert_eq!(
            selection_from_proxy(&mut proxy),
            AccessibilitySelectionResult::Changed
        );
    }

    #[test]
    fn proxy_seam_reads_and_revalidates_an_exact_selection() {
        let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
        let result = selection_from_proxy(&mut proxy);
        assert_eq!(
            result,
            AccessibilitySelectionResult::Exact(VerifiedAccessibilitySelection {
                text: Zeroizing::new("selected".to_owned()),
                application: Some("Reader".to_owned()),
                window: None,
                document_title: None,
                document_uri: None,
            })
        );
        assert_eq!(
            proxy
                .method_calls
                .iter()
                .filter(|call| **call == "GetText")
                .count(),
            2
        );
        assert!(
            !proxy
                .method_calls
                .iter()
                .any(|call| call.contains("Clipboard"))
        );
    }

    #[test]
    fn exposed_window_and_document_attributes_keep_their_actual_roles() {
        let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
        proxy.window = Some("Fixture — Reader".to_owned());
        proxy
            .nodes
            .get_mut(&AccessibleNode::test("focus").path)
            .unwrap()
            .interfaces
            .push(DOCUMENT_INTERFACE.to_owned());
        proxy.attributes = vec![
            ("Title".to_owned(), "Actual document title".to_owned()),
            (
                "DocURL".to_owned(),
                "file:///tmp/synthetic-fixture.odt".to_owned(),
            ),
        ];
        let AccessibilitySelectionResult::Exact(result) = selection_from_proxy(&mut proxy) else {
            panic!("exact selection");
        };
        assert_eq!(result.window.as_deref(), Some("Fixture — Reader"));
        assert_eq!(
            result.document_title.as_deref(),
            Some("Actual document title")
        );
        assert_eq!(
            result.document_uri.as_deref(),
            Some("file:///tmp/synthetic-fixture.odt")
        );
        assert!(proxy.method_calls.contains(&"GetAttributes"));
    }

    /// Every element of a Chromium window is a document. `path` leads from the
    /// window down to the focused text.
    fn chromium_selection(path: &[(&'static str, &'static str)]) -> VerifiedAccessibilitySelection {
        let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
        proxy.window = Some("Case report - Google Chrome".to_owned());
        let focus = AccessibleNode::test("focus");
        let mut parent = AccessibleNode::test("window");
        let empty = FakeNode {
            focused: false,
            children: vec![],
            interfaces: vec![DOCUMENT_INTERFACE.to_owned()],
            ..proxy.nodes[&focus.path].clone()
        };
        for (index, document) in path.iter().enumerate() {
            let node = if index + 1 == path.len() {
                focus.clone()
            } else {
                AccessibleNode::test(&format!("part{index}"))
            };
            proxy.nodes.get_mut(&parent.path).unwrap().children = vec![node.clone()];
            proxy
                .nodes
                .entry(node.path.clone())
                .or_insert_with(|| empty.clone());
            proxy.documents.insert(node.path.clone(), *document);
            parent = node;
        }
        proxy
            .nodes
            .get_mut(&focus.path)
            .unwrap()
            .interfaces
            .push(DOCUMENT_INTERFACE.to_owned());
        proxy.focused_matches = Some(vec![focus]);
        let AccessibilitySelectionResult::Exact(selected) = selection_from_proxy(&mut proxy) else {
            panic!("exact selection");
        };
        selected
    }

    /// A document whose application fails to say what it is.
    const UNANSWERED: &str = "unanswered";

    #[test]
    fn a_pdf_in_chromium_has_the_address_outside_its_viewer() {
        let file = "file:///tmp/case.pdf";
        let viewer = "chrome-extension://mhjfbmdgcfjbbpaeojofohoefgiehjai/index.html";
        let mut path = vec![("", ""); 5];
        path.extend([("", file); 3]);
        path.extend([("", viewer); 7]);
        path.extend([("", ""), ("", ""), ("PDF document containing 1 page", "")]);
        assert_eq!(path.len(), 18);
        let selected = chromium_selection(&path);
        assert_eq!(selected.document_uri.as_deref(), Some(file));
        // The window has the title, the viewer only a description.
        assert_eq!(selected.document_title, None);
        assert_eq!(
            selected.window.as_deref(),
            Some("Case report - Google Chrome")
        );
    }

    #[test]
    fn an_element_of_a_page_does_not_name_it_and_other_addresses_are_not_replaced() {
        let page = "https://example.test/article";
        let selected = chromium_selection(&[
            ("", ""),
            ("An article", page),
            ("", page),
            ("Write a comment", page),
        ]);
        assert_eq!(selected.document_title.as_deref(), Some("An article"));
        assert_eq!(selected.document_uri.as_deref(), Some(page));

        let framed = "https://frame.example.test/";
        let selected = chromium_selection(&[("An article", page), ("A frame", framed)]);
        assert_eq!(selected.document_title.as_deref(), Some("A frame"));
        assert_eq!(selected.document_uri.as_deref(), Some(framed));

        for kept_out in [
            "chrome-extension://abcdefghijklmnopabcdefghijklmnop/panel.html",
            "https://user:password@example.test/",
            "about:blank",
        ] {
            let selected = chromium_selection(&[("An article", page), ("Inner", kept_out)]);
            assert_eq!(selected.document_uri, None, "{kept_out}");
            assert_eq!(selected.document_title.as_deref(), Some("Inner"));
        }
        // Nothing is known about this one, so the page around it does not stand in.
        let selected = chromium_selection(&[("An article", page), ("Inner", UNANSWERED)]);
        assert_eq!(selected.document_uri, None);
        assert_eq!(selected.document_title.as_deref(), Some("Inner"));
    }

    #[test]
    fn window_title_alone_never_becomes_a_document_and_uri_credentials_are_omitted() {
        let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
        proxy.window = Some("/srv/someone/book.pdf".to_owned());
        let AccessibilitySelectionResult::Exact(result) = selection_from_proxy(&mut proxy) else {
            panic!("exact selection");
        };
        assert!(result.document_title.is_none());
        assert!(result.document_uri.is_none());
        for uri in [
            "javascript:alert(1)",
            "https://user:password@example.test/a",
            "file:///tmp/a\n",
        ] {
            assert!(observed_document_uri(uri).is_none());
        }
    }

    #[test]
    fn collection_reaches_deep_office_text_without_scanning_toolbar_children() {
        let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
        let focus = AccessibleNode::test("focus");
        let mut parent = AccessibleNode::test("window");
        let mut empty = proxy.nodes[&parent.path].clone();
        empty.active = false;
        empty.children.clear();
        proxy.nodes.get_mut(&parent.path).unwrap().children.clear();
        for depth in 0..11 {
            let child = AccessibleNode::test(&format!("office-container-{depth}"));
            proxy.nodes.insert(child.path.clone(), empty.clone());
            proxy
                .nodes
                .get_mut(&parent.path)
                .unwrap()
                .children
                .push(child.clone());
            parent = child;
        }
        proxy
            .nodes
            .get_mut(&parent.path)
            .unwrap()
            .children
            .push(focus.clone());
        proxy.focused_matches = Some(vec![focus]);
        let AccessibilitySelectionResult::Exact(result) = selection_from_proxy(&mut proxy) else {
            panic!("deep office selection");
        };
        assert_eq!(&*result.text, "selected");
        assert_eq!(
            proxy
                .method_calls
                .iter()
                .filter(|&&call| call == "GetChildAtIndex")
                .count(),
            2
        );
        assert!(proxy.method_calls.contains(&"GetParent"));
    }

    #[test]
    fn collection_results_must_have_one_focused_text_descendant_of_the_active_window() {
        for invalid in ["unfocused", "foreign", "ambiguous"] {
            let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
            let focus = AccessibleNode::test("focus");
            proxy.focused_matches = Some(vec![focus.clone()]);
            match invalid {
                "unfocused" => proxy.nodes.get_mut(&focus.path).unwrap().focused = false,
                "foreign" => proxy
                    .nodes
                    .get_mut(&AccessibleNode::test("window").path)
                    .unwrap()
                    .children
                    .clear(),
                "ambiguous" => proxy.focused_matches.as_mut().unwrap().push(focus),
                _ => unreachable!(),
            }
            assert_eq!(
                selection_from_proxy(&mut proxy),
                AccessibilitySelectionResult::Changed,
                "{invalid}"
            );
            assert!(!proxy.method_calls.contains(&"GetText"), "{invalid}");
        }
    }

    #[test]
    fn browser_content_after_toolbar_children_is_found_without_widening_global_budget() {
        let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
        let mut children = Vec::new();
        let empty = FakeNode {
            active: false,
            focused: false,
            role: 0,
            interfaces: Vec::new(),
            children: Vec::new(),
            selections: VecDeque::new(),
            text: VecDeque::new(),
            document: None,
        };
        for index in 0..31 {
            let child = AccessibleNode::test(&format!("browser-child-{index}"));
            proxy.nodes.insert(child.path.clone(), empty.clone());
            children.push(child);
        }
        proxy.nodes.get_mut("/org/example/window").unwrap().children = children.clone();
        let mut parent = children[29].clone();
        for depth in 0..4 {
            let child = AccessibleNode::test(&format!("content-container-{depth}"));
            proxy.nodes.insert(child.path.clone(), empty.clone());
            proxy
                .nodes
                .get_mut(&parent.path)
                .unwrap()
                .children
                .push(child.clone());
            parent = child;
        }
        proxy
            .nodes
            .get_mut(&parent.path)
            .unwrap()
            .children
            .push(AccessibleNode::test("focus"));
        let AccessibilitySelectionResult::Exact(selection) = selection_from_proxy(&mut proxy)
        else {
            panic!("browser content selection");
        };
        assert_eq!(&*selection.text, "selected");
        assert!(
            proxy
                .method_calls
                .iter()
                .filter(|&&method| method == "GetState")
                .count()
                < MAX_ACCESSIBILITY_NODES
        );
    }

    #[test]
    fn active_application_after_the_old_child_cap_is_found_newest_first() {
        let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
        let target_application = AccessibleNode::test("application");
        let mut applications = Vec::new();
        for index in 0..31 {
            let application = AccessibleNode::test(&format!("inactive-application-{index}"));
            proxy.nodes.insert(
                application.path.clone(),
                FakeNode {
                    active: false,
                    focused: false,
                    role: 0,
                    interfaces: vec![],
                    children: vec![],
                    selections: VecDeque::new(),
                    text: VecDeque::new(),
                    document: None,
                },
            );
            applications.push(application);
        }
        applications.push(target_application);
        proxy
            .nodes
            .get_mut("/org/example/root")
            .expect("desktop root")
            .children = applications;

        assert!(matches!(
            selection_from_proxy(&mut proxy),
            AccessibilitySelectionResult::Exact(_)
        ));
        assert!(
            proxy
                .method_calls
                .iter()
                .filter(|call| **call == "GetChildAtIndex")
                .count()
                <= 3,
            "the active newest application must be prioritized instead of scanning old apps"
        );
    }

    #[test]
    fn a_second_reading_stands_for_a_change_unless_the_time_ran_out() {
        use AccessibilitySelectionResult::{Changed, Empty, Secure, Unavailable};
        // Nothing selected any more, or other text of the same length.
        let mut emptied = FakeProxy::one_text(&[(0, 8), (0, 0)], &["selected"]);
        assert_eq!(selection_from_proxy(&mut emptied), Changed);
        let mut edited = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "replaced"]);
        assert_eq!(selection_from_proxy(&mut edited), Changed);

        let late = Instant::now();
        let ample = late + ACCESSIBILITY_TOTAL_BUDGET;
        assert_eq!(second_look(Unavailable, ample), Changed);
        assert_eq!(second_look(Unavailable, late), Unavailable);
        // An answer counts however late it came.
        assert_eq!(second_look(Empty, late), Changed);
        assert_eq!(second_look(Secure, late), Secure);
    }

    #[test]
    fn an_anchor_is_changed_only_when_it_is_seen_somewhere_else() {
        let node = AccessibleNode::test;
        let ample = Instant::now() + ACCESSIBILITY_TOTAL_BUDGET;
        let check = |application: &str, deadline| {
            let mut proxy = nested_selection();
            validate_anchor(
                &mut proxy,
                &node("focus"),
                &node("window"),
                &node(application),
                deadline,
            )
            .map_err(AccessibilitySelectionResult::from)
        };
        assert_eq!(check("application", ample), Ok(()));
        assert_eq!(
            check("other", ample),
            Err(AccessibilitySelectionResult::Changed)
        );
        assert_eq!(
            check("application", Instant::now()),
            Err(AccessibilitySelectionResult::Unavailable)
        );
    }

    #[test]
    fn a_background_window_that_claims_to_be_active_is_not_asked_for_the_selection() {
        // A newer application with a focused text field and nothing selected in it.
        let with_stray = || {
            let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
            let mut stray = FakeProxy::one_text(&[], &[]);
            for name in ["application", "window", "focus"] {
                let mut node = stray
                    .nodes
                    .remove(&AccessibleNode::test(name).path)
                    .expect("stray node");
                for child in &mut node.children {
                    child.path = child.path.replace("example/", "example/stray_");
                }
                let path = AccessibleNode::test(&format!("stray_{name}")).path;
                proxy.nodes.insert(path, node);
            }
            let stray = AccessibleNode::test("stray_application");
            proxy.processes = HashMap::from([
                (AccessibleNode::test("application").path, 100),
                (stray.path.clone(), 200),
            ]);
            proxy
                .nodes
                .get_mut("/org/example/root")
                .expect("desktop root")
                .children
                .push(stray);
            proxy
        };
        let read = |owner| {
            selection_from_proxy_until(
                &mut with_stray(),
                owner,
                Instant::now() + ACCESSIBILITY_TOTAL_BUDGET,
            )
        };
        assert_eq!(read(None), AccessibilitySelectionResult::Empty);
        assert!(matches!(
            read(Some(100)),
            AccessibilitySelectionResult::Exact(_)
        ));
        // An application accessibility does not know is no reason to ask another.
        assert_eq!(read(Some(300)), AccessibilitySelectionResult::Unavailable);
    }

    #[test]
    fn proxy_seam_returns_redacted_unavailable_or_empty_without_text() {
        let mut unavailable = FakeProxy::one_text(&[], &[]);
        assert_eq!(
            selection_from_proxy(&mut unavailable),
            AccessibilitySelectionResult::Empty
        );

        let mut inaccessible = FakeProxy::one_text(&[(0, 3)], &["one"]);
        inaccessible
            .nodes
            .get_mut("/org/example/focus")
            .expect("focus")
            .selections = VecDeque::from([Err(())]);
        assert_eq!(
            selection_from_proxy(&mut inaccessible),
            AccessibilitySelectionResult::Unavailable
        );
    }

    #[test]
    fn proxy_seam_rejects_oversized_secure_and_changed_selection() {
        let mut oversize = FakeProxy::one_text(
            &[(0, MAX_ACCESSIBILITY_SELECTION_CHARS + 1)],
            &["never read"],
        );
        assert_eq!(
            selection_from_proxy(&mut oversize),
            AccessibilitySelectionResult::Oversize
        );
        assert!(!oversize.method_calls.contains(&"GetText"));

        let mut secure = FakeProxy::one_text(&[(0, 3)], &["not read"]);
        secure
            .nodes
            .get_mut("/org/example/focus")
            .expect("focus")
            .role = ATSPI_ROLE_PASSWORD_TEXT;
        assert_eq!(
            selection_from_proxy(&mut secure),
            AccessibilitySelectionResult::Secure
        );
        assert!(!secure.method_calls.contains(&"GetText"));

        let mut changed = FakeProxy::one_text(&[(0, 3), (0, 4)], &["one", "ones"]);
        assert_eq!(
            selection_from_proxy(&mut changed),
            AccessibilitySelectionResult::Changed
        );
    }

    #[test]
    fn document_selection_resolved_to_password_text_is_never_read() {
        let mut proxy = FakeProxy::one_text(&[(0, 6)], &["public"]);
        let password = AccessibleNode::test("password");
        proxy.nodes.insert(
            password.path.clone(),
            FakeNode {
                active: false,
                focused: false,
                role: ATSPI_ROLE_PASSWORD_TEXT,
                interfaces: vec![TEXT_INTERFACE.to_owned()],
                children: vec![],
                selections: VecDeque::new(),
                text: VecDeque::from([Ok("secret".to_owned())]),
                document: None,
            },
        );
        let focus = AccessibleNode::test("focus");
        let focus_node = proxy.nodes.get_mut(&focus.path).expect("focus");
        focus_node.interfaces.push(DOCUMENT_INTERFACE.to_owned());
        focus_node.document = Some(vec![DocumentSelection {
            start_node: password.clone(),
            start: 0,
            end_node: password,
            end: 6,
        }]);

        assert_eq!(
            selection_from_proxy(&mut proxy),
            AccessibilitySelectionResult::Secure
        );
        assert!(!proxy.method_calls.contains(&"GetText"));
    }

    #[test]
    fn document_selection_is_used_only_when_it_is_a_single_same_object_range() {
        let mut proxy = FakeProxy::one_text(&[(0, 8), (0, 8)], &["selected", "selected"]);
        let focus = AccessibleNode::test("focus");
        let document = DocumentSelection {
            start_node: focus.clone(),
            start: 0,
            end_node: focus,
            end: 8,
        };
        let node = proxy.nodes.get_mut("/org/example/focus").expect("focus");
        node.interfaces.push(DOCUMENT_INTERFACE.to_owned());
        node.document = Some(vec![document]);
        assert!(matches!(
            selection_from_proxy(&mut proxy),
            AccessibilitySelectionResult::Exact(_)
        ));
        assert!(proxy.method_calls.contains(&"GetTextSelections"));
        assert!(!proxy.method_calls.contains(&"GetNSelections"));
    }

    #[test]
    fn limits_are_literal_and_the_module_has_no_passive_or_clipboard_path() {
        let source = include_str!("accessibility_selection.rs");
        assert_eq!(MAX_ACCESSIBILITY_NODES, 96);
        assert_eq!(MAX_ACCESSIBILITY_DEPTH, 16);
        assert_eq!(MAX_ACCESSIBILITY_ANCESTORS, 32);
        assert_eq!(MAX_ACCESSIBILITY_APPLICATIONS, 64);
        assert_eq!(MAX_ACCESSIBILITY_CHILDREN_PER_NODE, 64);
        assert!(source.contains("MAX_ACCESSIBILITY_TEXT_REPLY_BODY_BYTES"));
        assert!(source.contains("MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES"));
        assert!(source.contains("MAX_ACCESSIBILITY_INTERFACES_REPLY_BODY_BYTES"));
        assert!(source.contains("MAX_ACCESSIBILITY_DOCUMENT_REPLY_BODY_BYTES"));
        assert!(source.contains("GetNSelections"));
        assert!(source.contains("GetSelection"));
        assert!(source.contains("GetTextSelections"));
        assert!(source.contains("Zeroizing"));
        let event_listener = concat!("Event", "Listener");
        let clipboard_read = concat!("read_", "system_");
        let match_subscription = concat!("add_", "match");
        for forbidden in [event_listener, match_subscription, clipboard_read] {
            assert!(!source.contains(forbidden));
        }
    }

    #[test]
    fn hostile_raw_text_reply_is_rejected_before_string_deserialization() {
        use std::cell::Cell;

        let deserialized = Cell::new(false);
        let result = decode_bounded_text_reply(MAX_ACCESSIBILITY_TEXT_REPLY_BODY_BYTES + 1, || {
            deserialized.set(true);
            Ok("must never deserialize".to_owned())
        });
        assert_eq!(result, Err(()));
        assert!(
            !deserialized.get(),
            "the raw transport-body guard must run before String allocation"
        );
    }

    #[test]
    fn hostile_variable_reply_classes_are_rejected_before_deserialization() {
        use std::cell::Cell;

        for (class, cap) in [
            ("routing", MAX_ACCESSIBILITY_ROUTING_REPLY_BODY_BYTES),
            ("state", MAX_ACCESSIBILITY_STATE_REPLY_BODY_BYTES),
            ("interfaces", MAX_ACCESSIBILITY_INTERFACES_REPLY_BODY_BYTES),
            (
                "document selections",
                MAX_ACCESSIBILITY_DOCUMENT_REPLY_BODY_BYTES,
            ),
            ("metadata", MAX_ACCESSIBILITY_METADATA_REPLY_BODY_BYTES),
        ] {
            let deserialized = Cell::new(false);
            let result = decode_bounded_reply(
                cap + 1,
                cap,
                || {
                    deserialized.set(true);
                    Ok("must never deserialize".to_owned())
                },
                |_| true,
            );
            assert_eq!(result, Err(()), "{class}");
            assert!(
                !deserialized.get(),
                "{class} body must be rejected before allocating its decoded value"
            );
        }
    }

    #[test]
    fn variable_reply_semantic_caps_remain_enforced_after_decode() {
        assert_eq!(
            decode_bounded_reply(
                0,
                MAX_ACCESSIBILITY_STATE_REPLY_BODY_BYTES,
                || Ok(vec![0_u32; MAX_ACCESSIBILITY_STATE_WORDS + 1]),
                |words: &Vec<u32>| words.len() <= MAX_ACCESSIBILITY_STATE_WORDS,
            ),
            Err(())
        );
        assert!(!bounded_interface_names(&[
            "x".repeat(MAX_ACCESSIBILITY_INTERFACE_NAME_BYTES + 1)
        ]));
        assert!(!bounded_routing_text(
            &"x".repeat(MAX_ACCESSIBILITY_ROUTING_BYTES + 1)
        ));
        assert!(!bounded_metadata_text(
            &"x".repeat(MAX_ACCESSIBILITY_METADATA_BYTES + 1)
        ));
    }

    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    #[test]
    fn every_variable_atspi_reply_uses_the_raw_bounded_deserialization_path() {
        let source = include_str!("accessibility_selection.rs");
        for method in [
            "GetAddress",
            "GetState",
            "GetChildAtIndex",
            "GetInterfaces",
            "GetText",
            "GetTextSelections",
            "GetAttributes",
            "Get",
        ] {
            let marker = format!("call_method(\"{method}\"");
            let (_, tail) = source
                .split_once(&marker)
                .unwrap_or_else(|| panic!("{method} must use call_method"));
            let next_method = tail.find("\n    fn ").unwrap_or(tail.len());
            let call = &tail[..next_method];
            assert!(
                call.contains("decode_bounded_reply") || call.contains("decode_bounded_text_reply"),
                "{method} must reject an oversized raw body before deserializing"
            );
        }
        for fixed_size_method in ["GetRole", "GetNSelections", "GetSelection"] {
            assert!(source.contains(&format!(".call(\"{fixed_size_method}\"")));
        }
        assert!(source.contains("&(ACCESSIBLE_INTERFACE, \"ChildCount\")"));
        assert!(source.contains(".call_method(\"Get\", &(ACCESSIBLE_INTERFACE, \"Name\"))"));
        assert!(source.contains("/org/a11y/atspi/accessible/root"));
        assert!(!source.contains("call_method(\"GetDesktop\""));
    }

    #[test]
    fn raw_text_reply_keeps_a_post_decode_byte_cap() {
        let result = decode_bounded_text_reply(0, || Ok("x".repeat(MAX_CAPTURE_BYTES + 1)));
        assert_eq!(result, Err(()));
    }

    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    #[test]
    fn stalled_connection_setup_expires_before_any_selection_query() {
        let deadline = Instant::now() + Duration::from_millis(20);
        let started = Instant::now();
        let mut proxy_was_created = false;
        let stalled = selection_from_connected_proxy(None, deadline, |_| {
            establish_connection_within_deadline(deadline, async {
                std::future::pending::<()>().await;
                Ok::<(), ()>(())
            })?;
            proxy_was_created = true;
            Ok(FakeProxy::one_text(&[(0, 3), (0, 3)], &["one", "one"]))
        });
        assert_eq!(stalled, AccessibilitySelectionResult::Unavailable);
        assert!(
            !proxy_was_created,
            "a timed-out session/auth setup must not reach any AT-SPI query"
        );
        assert!(started.elapsed() < Duration::from_secs(1));
    }
}
