import SwiftUI

enum Tab: Int, CaseIterable {
    case home, listening, reading, writing, attempts

    /// Skill tabs keep their English exam names in every language.
    var title: String {
        switch self {
        case .home: return tr("nav_home")
        case .listening: return "Listening"
        case .reading: return "Reading"
        case .writing: return "Writing"
        case .attempts: return tr("attempts")
        }
    }
    var icon: String { ["house", "headphones", "book", "pencil", "clock"][rawValue] }
    var module: String? { [nil, "listening", "reading", "writing", nil][rawValue] }
}

struct MainView: View {
    @EnvironmentObject private var router: Router

    var body: some View {
        TabView(selection: $router.tab) {
            ForEach(Tab.allCases, id: \.self) { t in
                NavigationStack(path: router.path(t)) {
                    root(t)
                        .navigationDestination(for: Route.self) { route in
                            switch route {
                            case .test(let id, let skill): TestDetailView(testId: id, skill: skill)
                            case .result(let id): ResultView(attemptId: id)
                            case .profile: ProfileView()
                            case .fullTests: TestsView(title: tr("full_tests"), module: nil, full: true)
                            }
                        }
                }
                .tabItem { Label(t.title, systemImage: t.icon) }
                .tag(t)
            }
        }
    }

    @ViewBuilder
    private func root(_ t: Tab) -> some View {
        switch t {
        case .home: HomeView()
        case .attempts: HistoryView()
        default: TestsView(title: t.title, module: t.module, full: false)
        }
    }
}

struct AttemptRow: View {
    let item: AttemptSummary

    var body: some View {
        HStack(spacing: 12) {
            VStack(alignment: .leading, spacing: 4) {
                Text(item.test.name ?? "Test").font(.headline).lineLimit(1)
                Text("\(modules) · \(Fmt.shortDate(item.startedAt))").font(.subheadline).foregroundStyle(.secondary)
            }
            Spacer()
            if item.status == "completed" {
                let b = item.bands
                Pill(text: "Band \(Fmt.band(b?.overall ?? b?.listening ?? b?.reading ?? b?.writing))", bg: Mn.greenSoft, fg: Mn.green)
            } else {
                Pill(text: tr("in_progress"), bg: Mn.accentSoft, fg: Mn.accentDark)
            }
        }
        .padding(.vertical, 4)
    }

    private var modules: String {
        if let m = item.module { return Fmt.module(m) }
        if let list = item.modules, !list.isEmpty { return list.map(Fmt.module).joined(separator: " · ") }
        return tr("full_test")
    }
}

struct HomeView: View {
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var router: Router
    @State private var attempts: [AttemptSummary]?
    @State private var tests: [TestItem] = []
    @State private var error: String?

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 16) {
                // The name is the screen title; the greeting (written to go before it) sits under it without the comma.
                Text(greeting.trimmingCharacters(in: CharacterSet(charactersIn: ", "))).font(.subheadline).foregroundStyle(.secondary)

                if let error { ErrorCard(message: error) { Task { await load() } } }

                if let done = attempts?.first(where: { $0.status == "completed" }) {
                    NavigationLink(value: Route.result(done.id)) { bandCard(done) }.buttonStyle(.plain)
                } else {
                    VStack(alignment: .leading, spacing: 6) {
                        Text(tr("first_test_title")).font(.system(size: 18, weight: .bold)).foregroundStyle(Mn.ink)
                        Text(tr("first_test_text")).font(.system(size: 14)).foregroundStyle(Mn.muted)
                    }
                    .frame(maxWidth: .infinity, alignment: .leading).padding(20).glass(radius: 28)
                }

                if let running = attempts?.first(where: { $0.status != "completed" }) {
                    Button { router.openExam(running.id) } label: { continueCard(running) }.buttonStyle(.plain)
                }

                Text(tr("modules")).font(.title3.bold())
                HStack(spacing: 10) {
                    moduleTile("Listening", icon: "headphones", tint: Mn.listeningTint, bg: Color(hex: 0x38BDF8, alpha: 0.18)) { router.show(.listening) }
                    moduleTile("Reading", icon: "book", tint: Mn.accentDark, bg: Mn.accentSoft) { router.show(.reading) }
                    moduleTile("Writing", icon: "pencil", tint: Mn.writingTint, bg: Color(hex: 0xEC4899, alpha: 0.16)) { router.show(.writing) }
                }

                HStack {
                    Text(tr("full_tests")).font(.title3.bold())
                    Spacer()
                    NavigationLink(tr("all"), value: Route.fullTests)
                }
                ForEach(tests) { t in
                    NavigationLink(value: Route.test(t.id)) {
                        HStack {
                            VStack(alignment: .leading, spacing: 3) {
                                Text(t.name).font(.system(size: 15, weight: .bold)).foregroundStyle(Mn.ink)
                                Text([t.folder?.name.trimmingCharacters(in: .whitespaces), t.modules.map { String($0.title.prefix(1)) }.joined(separator: " · "), Fmt.minutes(t.modules.reduce(0) { $0 + ($1.durationSeconds ?? 0) })].compactMap { $0 }.joined(separator: " · "))
                                    .font(.system(size: 13)).foregroundStyle(Mn.subtle)
                            }
                            Spacer()
                            Image(systemName: "chevron.right").foregroundStyle(Mn.subtle)
                        }
                        .padding(16).glass(radius: 22)
                    }
                    .buttonStyle(.plain)
                }
            }
            .padding(.horizontal, 20)
            .padding(.bottom, 20)
        }
        .background { GlassBackground(variant: 0) }
        .navigationTitle(session.user?.name.split(separator: " ").first.map(String.init) ?? tr("student"))
        .toolbar {
            ToolbarItem(placement: .topBarTrailing) {
                NavigationLink(value: Route.profile) {
                    Image(systemName: "person.crop.circle")
                }
                .accessibilityLabel(tr("profile"))
            }
        }
        .refreshable { await load() }
        .task { await load() }
    }

    private var greeting: String {
        switch Calendar.current.component(.hour, from: Date()) {
        case 5...10: return tr("good_morning")
        case 11...17: return tr("good_day")
        default: return tr("good_evening")
        }
    }

    private func load() async {
        error = nil
        // In parallel, each from the cache first (the network is the slow part on phones).
        async let a: Void = API.shared.cached("attempts", query: ["page": "1"]) { (r: AttemptsResponse) in attempts = r.data }
        async let t: Void = API.shared.cached("tests", query: ["full": "1"]) { (r: TestsResponse) in
            tests = Array(r.data.filter { $0.modules.count >= 3 }.prefix(4))
        }
        async let me: UserResponse? = try? API.shared.send(.get, "me")
        do {
            _ = try await (a, t)
        } catch {
            self.error = error.localizedDescription
        }
        if let me = await me { session.update(me.user) }
    }

    private func bandCard(_ item: AttemptSummary) -> some View {
        let b = item.bands
        return HStack(spacing: 18) {
            BandRing(value: b?.overall ?? b?.listening ?? b?.reading ?? b?.writing)
            VStack(alignment: .leading, spacing: 8) {
                Text(b?.overall != nil ? tr("last_overall") : tr("last_result")).font(.system(size: 13, weight: .semibold)).foregroundStyle(Mn.subtle)
                HStack(spacing: 6) {
                    if let v = b?.listening { Pill(text: "L \(Fmt.band(v))") }
                    if let v = b?.reading { Pill(text: "R \(Fmt.band(v))") }
                    if let v = b?.writing { Pill(text: "W \(Fmt.band(v))") }
                }
                Text(tr("see_result")).font(.system(size: 14, weight: .semibold)).foregroundStyle(Mn.accent)
            }
            Spacer()
        }
        .padding(18).glass(radius: 28)
    }

    private func continueCard(_ item: AttemptSummary) -> some View {
        VStack(alignment: .leading, spacing: 10) {
            Text(tr("continue_caps")).font(.system(size: 12, weight: .bold)).foregroundStyle(Color(hex: 0xE0E7FF)).tracking(1)
            Text((item.test.name ?? "Test") + (item.module.map { " · " + Fmt.module($0) } ?? "")).font(.system(size: 18, weight: .bold)).foregroundStyle(.white)
            Text(tr("unfinished")).font(.system(size: 14)).foregroundStyle(Color(hex: 0xE0E7FF))
            Text(tr("continue_")).font(.system(size: 14, weight: .bold)).foregroundStyle(Color(hex: 0x4338CA))
                .padding(.horizontal, 18).padding(.vertical, 10).background(.white, in: Capsule())
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .padding(18)
        .background(Mn.accent, in: RoundedRectangle(cornerRadius: 24, style: .continuous))
        .shadow(color: Mn.accent.opacity(0.35), radius: 14, y: 10)
    }

    private func moduleTile(_ title: String, icon: String, tint: Color, bg: Color, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            VStack(alignment: .leading, spacing: 10) {
                Image(systemName: icon).font(.system(size: 16, weight: .semibold)).foregroundStyle(tint)
                    .frame(width: 36, height: 36).background(bg, in: RoundedRectangle(cornerRadius: 12))
                Text(title).font(.system(size: 14, weight: .bold)).foregroundStyle(Mn.ink)
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            .padding(.horizontal, 12).padding(.vertical, 14)
            .glass(radius: 22)
        }
        .buttonStyle(.plain)
    }
}

struct HistoryView: View {
    @EnvironmentObject private var router: Router
    @State private var items: [AttemptSummary]?
    @State private var page = 1
    @State private var lastPage = 1
    @State private var error: String?

    var body: some View {
        List {
            if let error {
                Section { ErrorCard(message: error) { Task { await load(1) } } }
            }
            ForEach(items ?? []) { a in
                if a.status == "completed" {
                    NavigationLink(value: Route.result(a.id)) { AttemptRow(item: a) }
                } else {
                    Button { router.openExam(a.id) } label: { AttemptRow(item: a) }.tint(.primary)
                }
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
                ContentUnavailableView(tr("no_attempts"), systemImage: "clock", description: Text(tr("no_attempts_text")))
            }
        }
        .navigationTitle(tr("attempts"))
        .refreshable { await load(1) }
        .task { await load(1) }
    }

    private func load(_ p: Int) async {
        error = nil
        do {
            let show = { (r: AttemptsResponse) in
                items = p == 1 ? r.data : (items ?? []) + r.data
                page = p
                lastPage = r.meta?.lastPage ?? 1
            }
            if p == 1 { try await API.shared.cached("attempts", query: ["page": "1"], show: show) }
            else { show(try await API.shared.send(.get, "attempts", query: ["page": String(p)])) }
        } catch {
            self.error = error.localizedDescription
        }
    }
}

struct ProfileView: View {
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var prefs: Prefs
    @EnvironmentObject private var router: Router
    @State private var editing = false
    @State private var newName = ""
    @State private var confirmDelete = false
    @State private var error: String?

    var body: some View {
        Form {
            Section {
                HStack(spacing: 14) {
                    Avatar(name: session.user?.name ?? "", size: 56)
                    VStack(alignment: .leading, spacing: 4) {
                        Text(session.user?.name ?? "").font(.headline)
                        if let e = session.user?.email ?? session.user?.username { Text(mask(e)).font(.subheadline).foregroundStyle(.secondary) }
                        Pill(text: tr("mynine_student"), bg: Mn.accentSoft, fg: Mn.accentDark)
                    }
                }
                .padding(.vertical, 4)
                Button { newName = session.user?.name ?? ""; editing = true } label: {
                    Label(tr("change_name"), systemImage: "person.text.rectangle")
                }
            }

            Section {
                LabeledContent {
                    Text(session.user?.telegramConnected == true ? tr("connected") : tr("not_connected"))
                        .foregroundStyle(session.user?.telegramConnected == true ? Mn.green : .secondary)
                } label: {
                    Label("Telegram", systemImage: "paperplane")
                }
                Button { router.show(.attempts) } label: {
                    Label(tr("history"), systemImage: "clock")
                }
                Picker(selection: $prefs.language) {
                    ForEach(Prefs.Language.allCases, id: \.self) { Text(prefs.languageName($0)).tag($0) }
                } label: {
                    Label(tr("language"), systemImage: "globe")
                }
                Picker(selection: $prefs.theme) {
                    ForEach(Prefs.Theme.allCases, id: \.self) { Text(prefs.themeName($0)).tag($0) }
                } label: {
                    Label(tr("theme"), systemImage: "moon")
                }
            }

            Section {
                Button {
                    Task {
                        _ = try? await API.shared.data(.post, "auth/logout")
                        session.clear()
                    }
                } label: {
                    Label(tr("exit"), systemImage: "rectangle.portrait.and.arrow.right")
                }
                Button(role: .destructive) { confirmDelete = true } label: {
                    Label(tr("delete_account"), systemImage: "trash")
                }
            } footer: {
                VStack(alignment: .leading, spacing: 8) {
                    if let error { Text(error).foregroundStyle(Mn.red) }
                    HStack(spacing: 0) {
                        Text("Mynine \(API.shared.appVersion) · ")
                        Link(tr("privacy"), destination: API.shared.baseURL.appendingPathComponent("privacy"))
                    }
                }
            }
        }
        .navigationTitle(tr("profile"))
        .navigationBarTitleDisplayMode(.inline)
        .alert(tr("name"), isPresented: $editing) {
            TextField(tr("full_name"), text: $newName)
            Button(tr("save")) {
                Task {
                    do {
                        let r: UserResponse = try await API.shared.send(.patch, "me", body: ["name": newName.trimmingCharacters(in: .whitespaces)])
                        session.update(r.user)
                    } catch { self.error = error.localizedDescription }
                }
            }
            Button(tr("cancel"), role: .cancel) {}
        }
        .alert(tr("delete_q"), isPresented: $confirmDelete) {
            Button(tr("delete"), role: .destructive) {
                Task {
                    do {
                        _ = try await API.shared.data(.delete, "me")
                        session.clear()
                    } catch { self.error = error.localizedDescription }
                }
            }
            Button(tr("cancel"), role: .cancel) {}
        } message: {
            Text(tr("delete_text"))
        }
    }

    private func mask(_ value: String) -> String {
        guard let at = value.firstIndex(of: "@"), value.distance(from: value.startIndex, to: at) > 1 else { return value }
        let count = min(6, value.distance(from: value.startIndex, to: at) - 1)
        return String(value.first!) + String(repeating: "•", count: count) + String(value[at...])
    }
}
