import { Suspense, lazy, useEffect } from "react";
import { Routes, Route, useLocation } from "react-router-dom";
import { IntroProvider } from "./context/IntroContext";
import { ThemeProvider } from "./context/ThemeContext";
import { SiteDataProvider } from "./context/SiteDataContext";

import CustomCursor from "./components/CustomCursor";
import ThemeToggle from "./components/ThemeToggle";
import { useSiteData } from "./hooks/useSiteData";
import UnderConstruction from "./pages/UnderConstruction";
import { updatePageSEO } from "./lib/seo";

const HomeMain = lazy(() => import("./pages/HomeMain"));
const AdminDashboard = lazy(() => import("./components/AdminDashboard"));
const DynamicPage = lazy(() => import("./pages/DynamicPage"));
const NotFound = lazy(() => import("./pages/NotFound"));
const Careers = lazy(() => import("./pages/Careers"));
const JobDetail = lazy(() => import("./pages/JobDetail"));

function AppInner() {
  const { siteData, loading } = useSiteData();
  const location = useLocation();

  useEffect(() => {
    if (location.pathname === "/admin" || location.pathname.startsWith("/admin/")) {
      updatePageSEO({
        title: "Admin Dashboard",
        robots: "noindex, nofollow",
        canonicalUrl: location.pathname
      });
    }
  }, [location.pathname]);

  // Only trust the maintenance flag once fresh content has arrived from the API.
  // The bundled defaults and a browser's cached copy can be stale, and must
  // never put visitors on the maintenance screen by themselves.
  const isUnderConstruction = !loading && siteData?.theme?.underConstruction === true;
  const isAdminPath = window.location.pathname.startsWith("/admin");

  let isAdminLoggedIn = false;
  try {
    isAdminLoggedIn = !!localStorage.getItem("adminToken");
  } catch (err) {
    // Fail-safe for security/private-browsing settings
  }

  if (isUnderConstruction && !isAdminPath && !isAdminLoggedIn) {
    return (
      <ThemeProvider>
        <CustomCursor />
        <UnderConstruction logoConfig={siteData?.logo} />
      </ThemeProvider>
    );
  }

  return (
    <ThemeProvider>
      <IntroProvider>
        <CustomCursor />
        {/* Vertical Sticky Theme Toggle Widget on Left Margin */}
        <div className="fixed left-3 sm:left-6 top-1/2 -translate-y-1/2 z-[999]">
          <ThemeToggle orientation="vertical" layoutId="theme-toggle-sticky-left" />
        </div>
        <Suspense fallback={null}>
          <Routes>
            <Route path="/" element={<HomeMain siteData={siteData} />} />
            <Route path="/admin" element={<AdminDashboard />} />
            <Route path="/careers" element={<Careers />} />
            <Route path="/careers/:slug" element={<JobDetail />} />
            <Route path="/:slug" element={<DynamicPage />} />
            <Route path="*" element={<NotFound />} />
          </Routes>
        </Suspense>
      </IntroProvider>
    </ThemeProvider>
  );
}

export default function App() {
  return (
    <SiteDataProvider>
      <AppInner />
    </SiteDataProvider>
  );
}
