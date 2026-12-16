import React, { createContext, useContext, useState } from "react";

// The intro animation (centered logo that slid into the header) was removed.
// This context now only shares the logo config between Header and Footer.
// isTransitioned/isLoaded stay true and shouldPlay false so components that
// still read them render in their normal, post-intro state.

interface IntroContextType {
  isTransitioned: boolean;
  isLoaded: boolean;
  shouldPlay: boolean;
  logoConfig?: any;
  setLogoConfig: (config: any) => void;
}

const IntroContext = createContext<IntroContextType>({
  isTransitioned: true,
  isLoaded: true,
  shouldPlay: false,
  setLogoConfig: () => {},
});

export const useIntroAnimation = () => useContext(IntroContext);

export const IntroProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [logoConfig, setLogoConfig] = useState<any>(null);

  return (
    <IntroContext.Provider
      value={{
        isTransitioned: true,
        isLoaded: true,
        shouldPlay: false,
        logoConfig,
        setLogoConfig,
      }}
    >
      {children}
    </IntroContext.Provider>
  );
};
