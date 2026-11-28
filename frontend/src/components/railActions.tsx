import { createContext, useContext, useState, type ReactNode } from "react";
import type { IconDefinition } from "@fortawesome/free-solid-svg-icons";

export interface RailAction {
  id: string;
  icon: IconDefinition;
  label: string;
  description?: string;
  onClick: () => void;
}

/** Ações do módulo aberto, exibidas na barra lateral azul no lugar da lista de módulos. */
export interface RailActions {
  icon: IconDefinition;
  title: string;
  subtitle?: string;
  items: RailAction[];
  footer?: ReactNode;
}

interface RailActionsContextValue {
  acoes: RailActions | null;
  setAcoes: (acoes: RailActions | null) => void;
}

const RailActionsContext = createContext<RailActionsContextValue>({
  acoes: null,
  setAcoes: () => {},
});

export function RailActionsProvider({ children }: { children: ReactNode }) {
  const [acoes, setAcoes] = useState<RailActions | null>(null);
  return <RailActionsContext.Provider value={{ acoes, setAcoes }}>{children}</RailActionsContext.Provider>;
}

export const useRailActionsContext = () => useContext(RailActionsContext);
