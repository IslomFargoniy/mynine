import SwiftUI

@main
struct MynineApp: App {
    @StateObject private var session = Session.shared
    @StateObject private var prefs = Prefs.shared

    var body: some Scene {
        WindowGroup {
            RootView()
                .environmentObject(session)
                .environmentObject(prefs)
                .preferredColorScheme(prefs.colorScheme)
                .tint(Mn.accent)
                // A language change redraws every screen with the new strings.
                .id(prefs.language)
        }
    }
}

enum Route: Hashable {
    /// A test page; `skill` ticks only that module (opened from a skill tab).
    case test(Int, skill: String? = nil)
    case result(Int)
    case profile
    case fullTests
}

/// Navigation shared by the tabs: each tab has its own stack; the exam opens full screen.
@MainActor
final class Router: ObservableObject {
    #if DEBUG
    /// Simulator checks: `-e2eTab 1` opens Listening.
    @Published var tab: Tab = Tab(rawValue: UserDefaults.standard.integer(forKey: "e2eTab")) ?? .home
    #else
    @Published var tab: Tab = .home
    #endif
    @Published var paths: [Tab: NavigationPath] = [:]
    @Published var exam: ExamTarget?

    struct ExamTarget: Identifiable { let id: Int }

    func path(_ tab: Tab) -> Binding<NavigationPath> {
        Binding(get: { self.paths[tab] ?? NavigationPath() }, set: { self.paths[tab] = $0 })
    }

    func open(_ route: Route) { paths[tab, default: NavigationPath()].append(route) }
    func openExam(_ attemptId: Int) { exam = ExamTarget(id: attemptId) }

    /// Switch tab and show its first screen.
    func show(_ tab: Tab) {
        paths[tab] = NavigationPath()
        self.tab = tab
    }

    func examFinished(_ attemptId: Int) {
        exam = nil
        var path = NavigationPath()
        path.append(Route.result(attemptId))
        paths[tab] = path
    }
}

struct RootView: View {
    @EnvironmentObject private var session: Session
    @StateObject private var router = Router()

    var body: some View {
        Group {
            if session.user != nil {
                MainView()
                    .fullScreenCover(item: $router.exam) { target in
                        // The exam room is the white IELTS UI in both themes, its alerts included.
                        ExamView(attemptId: target.id) { router.examFinished(target.id) } onExit: { router.exam = nil }
                            .preferredColorScheme(.light)
                    }
                    .environmentObject(router)
            } else {
                LoginView()
            }
        }
        .animation(.easeInOut(duration: 0.2), value: session.user == nil)
        #if DEBUG
        .task { await debugLaunch() }
        #endif
    }

    #if DEBUG
    /// Simulator checks only: `-e2eToken <token>` signs in, `-e2eRoute test:1 | exam:2 | result:1` opens a screen.
    private func debugLaunch() async {
        let defaults = UserDefaults.standard
        if let token = defaults.string(forKey: "e2eToken") {
            API.shared.token = token
            if let me: UserResponse = try? await API.shared.send(.get, "me") { session.signIn(AuthResponse(token: token, user: me.user)) }
        }
        switch defaults.string(forKey: "e2eChild") {
        case "profile": router.open(.profile)
        case "fullTests": router.open(.fullTests)
        default: break
        }
        guard let route = defaults.string(forKey: "e2eRoute"), let id = Int(route.split(separator: ":").last ?? "") else { return }
        try? await Task.sleep(nanoseconds: 500_000_000)
        if route.hasPrefix("test:") { router.open(.test(id)) }
        if route.hasPrefix("result:") { router.open(.result(id)) }
        if route.hasPrefix("exam:") { router.openExam(id) }
    }
    #endif
}
