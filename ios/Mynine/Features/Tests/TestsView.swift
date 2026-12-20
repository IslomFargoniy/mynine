import SwiftUI

/// A skill tab (module = listening | reading | writing) or the full-test list (full, opened from home).
struct TestsView: View {
    let title: String
    let module: String?
    let full: Bool
    @State private var search = ""
    @State private var items: [TestItem]?
    @State private var page = 1
    @State private var lastPage = 1
    @State private var error: String?

    var body: some View {
        List {
            if let error {
                Section { ErrorCard(message: error) { Task { await load(1) } } }
            }
            ForEach(items ?? []) { t in
                NavigationLink(value: Route.test(t.id, skill: module)) { TestCard(test: t) }
            }
            if items != nil && page < lastPage {
                Button(tr("load_more")) { Task { await load(page + 1) } }
                    .frame(maxWidth: .infinity)
            }
        }
        .overlay {
            if items == nil && error == nil {
                ProgressView()
            } else if let items, items.isEmpty, error == nil {
                if search.isEmpty {
                    ContentUnavailableView(tr("nothing_found"), systemImage: "doc.text.magnifyingglass")
                } else {
                    ContentUnavailableView.search(text: search)
                }
            }
        }
        .navigationTitle(title)
        .searchable(text: $search, prompt: tr("search_hint"))
        .autocorrectionDisabled()
        .textInputAutocapitalization(.never)
        .refreshable { await load(1) }
        .task(id: search) {
            try? await Task.sleep(nanoseconds: search.isEmpty ? 0 : 350_000_000)
            if Task.isCancelled { return }
            items = nil
            await load(1)
        }
    }

    private func load(_ p: Int) async {
        error = nil
        do {
            let q = search.trimmingCharacters(in: .whitespaces)
            let query: [String: String?] = ["search": q.isEmpty ? nil : q, "module": module, "full": full ? "1" : nil, "page": String(p)]
            // A full test has content in all three skills (the server also checks; empty modules are not listed).
            let show = { (r: TestsResponse) in
                let data = full ? r.data.filter { $0.modules.count >= 3 } : r.data
                items = p == 1 ? data : (items ?? []) + data
                page = p
                lastPage = r.meta?.lastPage ?? 1
            }
            // The first page without a search comes from the cache at once, then from the network.
            if p == 1 && q.isEmpty { try await API.shared.cached("tests", query: query, show: show) }
            else { show(try await API.shared.send(.get, "tests", query: query)) }
        } catch {
            self.error = error.localizedDescription
        }
    }
}

struct TestCard: View {
    let test: TestItem

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            HStack {
                Text(test.name).font(.headline)
                Spacer()
                if test.inProgressAttemptId != nil { Pill(text: tr("in_progress"), bg: Mn.accentSoft, fg: Mn.accentDark) }
                else if test.lastFinishedAttemptId != nil { Pill(text: tr("solved"), bg: Mn.greenSoft, fg: Mn.green) }
            }
            HStack(spacing: 6) {
                ForEach(test.modules, id: \.typeId) { Pill(text: $0.title) }
                Text(Fmt.minutes(test.modules.reduce(0) { $0 + ($1.durationSeconds ?? 0) })).font(.subheadline).foregroundStyle(.secondary)
            }
            if let folder = test.folder { Text(folder.name).font(.subheadline).foregroundStyle(.secondary) }
        }
        .padding(.vertical, 4)
    }
}

struct TestDetailView: View {
    let testId: Int
    /// Opened from a skill tab: only that skill is ticked; the student may tick the others too.
    var skill: String?
    @EnvironmentObject private var router: Router
    @State private var test: TestItem?
    @State private var selected: Set<String> = []
    @State private var error: String?
    @State private var starting = false

    var body: some View {
        Form {
            if let error {
                Section { ErrorCard(message: error) { Task { await load() } } }
            }
            if let t = test {
                Section {
                    VStack(alignment: .leading, spacing: 6) {
                        Text(t.name).font(.title.bold())
                        Text([t.folder?.name.trimmingCharacters(in: .whitespaces) ?? "", t.variant == "general" ? "General Training" : "Academic", tr("module_count", t.modules.count), Fmt.minutes(t.modules.reduce(0) { $0 + ($1.durationSeconds ?? 0) })].filter { !$0.isEmpty }.joined(separator: " · "))
                            .font(.subheadline).foregroundStyle(.secondary)
                    }
                    .padding(.vertical, 4)
                }

                Section(tr("which_modules")) {
                    ForEach(t.modules, id: \.typeId) { m in
                        Toggle(isOn: Binding(
                            get: { selected.contains(m.type) },
                            set: { on in if on { selected.insert(m.type) } else { selected.remove(m.type) } }
                        )) {
                            VStack(alignment: .leading, spacing: 2) {
                                Text(m.title).font(.headline)
                                Text(tr("parts_questions", m.partsCount ?? 0, m.questionsCount ?? 0, Fmt.minutes(m.durationSeconds ?? 0))).font(.subheadline).foregroundStyle(.secondary)
                            }
                        }
                    }
                }

                Section(tr("rules")) {
                    rule("headphones", tr("rule_audio"))
                    rule("square.and.arrow.down", tr("rule_save"))
                    rule("timer", tr("rule_timer"))
                }
            }
        }
        .overlay { if test == nil && error == nil { ProgressView() } }
        .navigationTitle(tr("tests"))
        .navigationBarTitleDisplayMode(.inline)
        .safeAreaInset(edge: .bottom) {
            if let t = test {
                let chosen = t.modules.filter { selected.contains($0.type) }
                let all = chosen.count == t.modules.count
                VStack(spacing: 8) {
                    // Any combination: fewer than all modules go as "listening,reading"; all of them is the full test.
                    PrimaryButton(title: t.inProgressAttemptId != nil ? tr("continue_") : tr("start_with", Fmt.minutes(chosen.reduce(0) { $0 + ($1.durationSeconds ?? 0) })), loading: starting, enabled: !chosen.isEmpty) {
                        start(t, module: all ? nil : chosen.map(\.type).joined(separator: ","))
                    }
                    if let last = t.lastFinishedAttemptId {
                        NavigationLink(tr("see_last_result"), value: Route.result(last)).font(.subheadline.weight(.semibold))
                    }
                    if all && chosen.count > 1 { Text(tr("order")).font(.footnote).foregroundStyle(.secondary) }
                }
                .padding(.horizontal, 20).padding(.top, 12).padding(.bottom, 8)
                .background(.bar)
            }
        }
        .task { await load() }
    }

    private func rule(_ icon: String, _ text: String) -> some View {
        Label(text, systemImage: icon).font(.subheadline)
    }

    private func load() async {
        error = nil
        do {
            // Cached copy first, then the fresh one (its running / finished attempt ids decide the button).
            try await API.shared.cached("tests/\(testId)") { (r: TestResponse) in
                let first = test == nil
                test = r.test
                if first {
                    selected = skill.flatMap { s in r.test.modules.contains { $0.type == s } ? [s] : nil } ?? Set(r.test.modules.map(\.type))
                }
            }
        } catch {
            self.error = error.localizedDescription
        }
    }

    private func start(_ t: TestItem, module: String?) {
        starting = true
        Task {
            defer { starting = false }
            do {
                struct Body: Encodable { let testId: Int; let module: String? }
                let r: AttemptEnvelope = try await API.shared.send(.post, "attempts", body: Body(testId: t.id, module: module))
                router.openExam(r.attempt.id)
            } catch {
                self.error = error.localizedDescription
            }
        }
    }
}
