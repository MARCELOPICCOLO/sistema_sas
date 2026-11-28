import { useEffect, useRef, type ReactNode } from "react";
import type { IconDefinition } from "@fortawesome/free-solid-svg-icons";

import { useRailActionsContext, type RailAction } from "./railActions";

export type ModuleSidebarItem = RailAction;

interface ModuleSidebarProps {
  icon: IconDefinition;
  title: string;
  subtitle?: string;
  items: ModuleSidebarItem[];
  /** Texto opcional no rodapé (visível com a barra expandida). */
  footer?: ReactNode;
}

/**
 * Registra as operações do módulo (Caixa, Produtos, Equipe...) na barra
 * lateral azul. Não renderiza nada no lugar onde é usado.
 */
export default function ModuleSidebar({ icon, title, subtitle, items, footer }: ModuleSidebarProps) {
  const { setAcoes } = useRailActionsContext();

  // Os handlers mudam a cada render; a barra chama sempre a versão mais recente.
  const itensRef = useRef(items);
  itensRef.current = items;

  const chave = JSON.stringify([title, subtitle, items.map((i) => [i.id, i.label, i.description]), typeof footer === "string" || typeof footer === "number" ? footer : null]);

  useEffect(() => {
    setAcoes({
      icon,
      title,
      subtitle,
      footer,
      items: itensRef.current.map((item) => ({
        ...item,
        onClick: () => itensRef.current.find((i) => i.id === item.id)?.onClick(),
      })),
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [chave, setAcoes]);

  useEffect(() => () => setAcoes(null), [setAcoes]);

  return null;
}
